<?php

declare(strict_types=1);

namespace Moffhub\Billing\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Moffhub\Billing\Contracts\BillableInterface;
use Moffhub\Billing\Contracts\HostedCheckoutProvider;
use Moffhub\Billing\Enums\PaymentStatus;
use Moffhub\Billing\Enums\WalletSource;
use Moffhub\Billing\Enums\WalletTransactionType;
use Moffhub\Billing\Models\Payment;
use Moffhub\Billing\Models\WalletTransaction;
use Moffhub\Billing\PaymentManager;
use RuntimeException;

/**
 * Buys credits through the normal payment flow.
 *
 * start() creates a Payment tagged `type: wallet_topup` (credits and pack in its
 * metadata) and begins collecting it with the chosen provider. The wallet is
 * credited when the payment completes, whichever path completes it (a
 * synchronous provider, a webhook, a re-query job): complete() is called from the
 * PaymentReceived listener and is idempotent on the payment id, so a webhook
 * delivered twice credits once. A refunded top-up claws its credits back through
 * reversePayment().
 */
class WalletTopUpService
{
    public const string PAYMENT_TYPE = 'wallet_topup';

    public function __construct(
        protected SplitPaymentService $payments,
        protected WalletService $wallets,
    ) {}

    /**
     * The configured credit packs.
     *
     * @return array<string, array{slug: string, name: string, credits: int, price: int, currency: string}>
     */
    public function packs(): array
    {
        $configured = config('billing.wallet.packs', []);
        $packs = [];

        foreach (is_array($configured) ? $configured : [] as $slug => $pack) {
            if (! is_string($slug)) {
                continue;
            }
            if (! is_array($pack)) {
                continue;
            }
            if (! is_numeric($pack['credits'] ?? null)) {
                continue;
            }
            if (! is_numeric($pack['price'] ?? null)) {
                continue;
            }
            $currency = $pack['currency'] ?? billing_setting('currency', 'KES');
            $name = $pack['name'] ?? $slug;

            $packs[$slug] = [
                'slug' => $slug,
                'name' => is_string($name) ? $name : $slug,
                'credits' => (int) $pack['credits'],
                'price' => (int) $pack['price'],
                'currency' => is_string($currency) ? $currency : 'KES',
            ];
        }

        return $packs;
    }

    /**
     * Start a top-up: by pack slug, or with explicit credits and price when
     * billing.wallet.allow_custom_topup is on. Returns the (pending or already
     * completed) payment.
     *
     * @param  array<string, mixed>  $options  provider options (phone, reference, ...)
     *
     * @throws InvalidArgumentException for an unknown pack or a custom top-up that is not allowed
     */
    public function start(
        Model&BillableInterface $billable,
        ?string $packSlug = null,
        ?string $provider = null,
        array $options = [],
        ?int $credits = null,
        ?int $price = null,
        ?string $currency = null,
    ): Payment {
        $defaultProvider = billing_setting('default_provider', 'manual', $billable);
        $provider ??= is_string($defaultProvider) ? $defaultProvider : 'manual';

        $payment = $this->createPending($billable, $provider, $packSlug, $credits, $price, $currency);

        $this->payments->collectTranche($payment, $billable, $options);

        return $payment->refresh();
    }

    /**
     * Start a top-up the payer completes later on the provider's hosted page (a payment link).
     * The pending payment carries its own ulid as the session `reference`, which the provider
     * echoes on the callback, so the callback is matched to it even though it names the payment
     * intent and not the session. The link and its expiry are kept in the payment's metadata
     * (`payment_link_url`, `payment_link_expires_at`, `hosted_session_id`).
     *
     * @param  array<string, mixed>  $options  provider options (description, payer_email, success_url, cancel_url, metadata, ...)
     *
     * @throws InvalidArgumentException for an unknown pack or a custom top-up that is not allowed
     * @throws RuntimeException when the provider cannot open a hosted page or refuses the session; the payment is left failed
     */
    public function startHosted(
        Model&BillableInterface $billable,
        ?string $packSlug = null,
        string $provider = 'payorchestra',
        array $options = [],
        ?int $credits = null,
        ?int $price = null,
        ?string $currency = null,
    ): Payment {
        $driver = app(PaymentManager::class)->driver($provider);

        if (! $driver instanceof HostedCheckoutProvider) {
            throw new RuntimeException("The {$provider} provider cannot open a hosted payment page.");
        }

        $payment = $this->createPending($billable, $provider, $packSlug, $credits, $price, $currency);

        $session = $driver->createHostedSession($payment->amount, $payment->currency, array_merge($options, [
            'reference' => $payment->ulid,
        ]));

        if (! $session['success'] || $session['session_url'] === null || $session['session_id'] === null) {
            $payment->status = PaymentStatus::FAILED;
            $payment->failed_at = now();
            $payment->saveOrFail();

            throw new RuntimeException($session['error'] ?? 'The payment page could not be opened.');
        }

        $expiresAt = $session['expires_at'] ?? now()->addDay()->toIso8601String();

        $payment->provider_payment_id = $session['session_id'];
        $payment->metadata = array_merge($payment->metadata ?? [], [
            'hosted_session_id' => $session['session_id'],
            'payment_link_url' => $session['session_url'],
            'payment_link_expires_at' => $expiresAt,
        ]);
        $payment->saveOrFail();

        return $payment->refresh();
    }

    protected function createPending(
        Model&BillableInterface $billable,
        string $provider,
        ?string $packSlug,
        ?int $credits,
        ?int $price,
        ?string $currency,
    ): Payment {
        [$credits, $price, $currency, $packSlug, $packName] = $this->resolveOffer($billable, $packSlug, $credits, $price, $currency);

        $payment = new Payment([
            'ulid' => Str::ulid()->toBase32(),
            'amount' => $price,
            'currency' => $currency,
            'status' => PaymentStatus::PENDING,
            'payment_provider' => $provider,
            'metadata' => [
                'type' => self::PAYMENT_TYPE,
                'pack' => $packSlug,
                'pack_name' => $packName,
                'credits' => $credits,
            ],
        ]);
        $billable->payments()->save($payment);

        return $payment;
    }

    /**
     * Credit the wallet for a completed top-up payment, once. Returns the credit
     * row, or null when the payment is not a completed top-up.
     */
    public function complete(Payment $payment): ?WalletTransaction
    {
        $credits = $this->creditsOf($payment);

        if ($credits === null || ! $payment->isCompleted()) {
            return null;
        }

        $billable = $payment->billable;

        if (! $billable instanceof Model) {
            return null;
        }

        $name = $payment->metadata['pack_name'] ?? null;

        return $this->wallets->credit(
            $billable,
            $credits,
            WalletSource::TopUp,
            'payment:'.$payment->id,
            is_string($name) && $name !== '' ? 'Top-up: '.$name : 'Top-up',
            ['payment_ulid' => $payment->ulid, 'pack' => $payment->metadata['pack'] ?? null],
            $payment,
        );
    }

    /**
     * Take back the credits of a refunded top-up, in proportion to the amount
     * refunded (all of them for a full refund). Idempotent: it only claws back
     * what has not been clawed back already, and may leave the balance negative
     * when the credits were already spent. Returns the adjustment, or null when
     * nothing is owed.
     *
     * @param  int|null  $refundedAmount  cumulative amount refunded, minor units (default: the whole payment)
     */
    public function reversePayment(Payment $payment, ?int $refundedAmount = null): ?WalletTransaction
    {
        $credits = $this->creditsOf($payment);
        $billable = $payment->billable;

        if ($credits === null || $payment->amount < 1 || ! $billable instanceof Model) {
            return null;
        }

        $refunded = $refundedAmount ?? $this->refundedAmount($payment);
        $target = intdiv($credits * min($refunded, $payment->amount), $payment->amount);

        $alreadyClawed = -(int) WalletTransaction::query()
            ->where('payment_id', $payment->id)
            ->where('type', WalletTransactionType::Adjustment->value)
            ->where('source', WalletSource::Refund->value)
            ->sum('amount');

        $owed = $target - $alreadyClawed;

        if ($owed < 1) {
            return null;
        }

        return $this->wallets->adjust(
            $billable,
            -$owed,
            'Refunded top-up',
            WalletSource::Refund,
            'payment:'.$payment->id.':clawback:'.$target,
            ['payment_ulid' => $payment->ulid],
            true,
            $payment,
        );
    }

    /**
     * @return array{0: int, 1: int, 2: string, 3: string|null, 4: string|null} credits, price, currency, pack slug, pack name
     */
    protected function resolveOffer(Model $billable, ?string $packSlug, ?int $credits, ?int $price, ?string $currency): array
    {
        if ($packSlug !== null) {
            $pack = $this->packs()[$packSlug] ?? null;

            if ($pack === null) {
                throw new InvalidArgumentException("Unknown credit pack '{$packSlug}'.");
            }

            return [$pack['credits'], $pack['price'], $pack['currency'], $pack['slug'], $pack['name']];
        }

        if (! (bool) billing_setting('wallet.allow_custom_topup', config('billing.wallet.allow_custom_topup', false), $billable)) {
            throw new InvalidArgumentException('Choose a credit pack: custom top-ups are not enabled.');
        }

        if ($credits === null || $credits < 1 || $price === null || $price < 1) {
            throw new InvalidArgumentException('A custom top-up needs a positive number of credits and a positive price.');
        }

        $default = billing_setting('currency', 'KES', $billable);

        return [$credits, $price, $currency ?? (is_string($default) ? $default : 'KES'), null, null];
    }

    protected function creditsOf(Payment $payment): ?int
    {
        $metadata = $payment->metadata ?? [];

        if (($metadata['type'] ?? null) !== self::PAYMENT_TYPE || ! is_numeric($metadata['credits'] ?? null)) {
            return null;
        }

        $credits = (int) $metadata['credits'];

        return $credits > 0 ? $credits : null;
    }

    protected function refundedAmount(Payment $payment): int
    {
        $metadata = $payment->metadata ?? [];

        if (is_numeric($metadata['refunded_amount'] ?? null)) {
            return (int) $metadata['refunded_amount'];
        }

        return $payment->status === PaymentStatus::REFUNDED ? $payment->amount : 0;
    }
}
