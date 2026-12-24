<?php

declare(strict_types=1);

namespace Moffhub\Billing\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Moffhub\Billing\Contracts\BillableInterface;
use Moffhub\Billing\Enums\PaymentStatus;
use Moffhub\Billing\Events\PaymentFailed;
use Moffhub\Billing\Events\PaymentReceived;
use Moffhub\Billing\Models\Invoice;
use Moffhub\Billing\Models\Payment;

/**
 * Applies a confirmed webhook/re-query outcome to the matching Payment row.
 *
 * Shared by the webhook controller (verified callbacks, applied inline) and the
 * async re-query job (unverified callbacks, applied after the provider's status
 * API confirms the result), so both paths use the same locked, idempotent
 * settlement and event dispatch.
 */
class WebhookSettlement
{
    /** Metadata keys the product sets itself; a callback's metadata never overwrites them. */
    private const array PROTECTED_METADATA = [
        'type', 'pack', 'pack_name', 'credits', 'hosted_session_id',
        'payment_link', 'payment_link_url', 'payment_link_expires_at', 'payment_link_note',
    ];

    /**
     * Whether a still-pending payment exists for this provider payment id.
     * Used to avoid enqueuing re-query jobs for unknown/forged identifiers.
     */
    public function hasPendingPayment(string $providerPaymentId): bool
    {
        if ($providerPaymentId === '') {
            return false;
        }

        return Payment::query()
            ->where('provider_payment_id', $providerPaymentId)
            ->where('status', PaymentStatus::PENDING->value)
            ->exists();
    }

    /**
     * Settle a payment from a normalized provider status string. No-op for
     * non-terminal states, unknown ids, or rows already in the target state.
     *
     * The payment is found by the provider's payment id. A hosted payment link is
     * the exception: the row was created with the id of the hosted SESSION, but the
     * callback names the payment intent that the payer's attempt created, so a
     * caller that has verified the callback's signature may also pass the
     * product's own `$orderReference` (our payment ulid, sent as the session
     * reference). A reference match is only ever trusted together with the amount
     * and currency, which must equal the payment's, and once matched the row takes
     * the intent id so refunds and replays find it by id.
     *
     * Completed test money (`is_test`) never settles in production, and when an
     * `$amount` or `$currency` is supplied a completed callback that disagrees with
     * the payment settles nothing.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function settle(
        string $providerName,
        ?string $providerPaymentId,
        string $statusString,
        array $metadata = [],
        ?int $amount = null,
        ?string $currency = null,
        ?string $orderReference = null,
    ): void {
        if ($providerPaymentId === null || $providerPaymentId === '') {
            Log::warning("Billing webhook: Missing provider_payment_id from {$providerName}");

            return;
        }

        $newStatus = $this->mapStatus($statusString);

        if ($newStatus === null) {
            return;
        }

        $completedPaymentId = null;

        if ($newStatus === PaymentStatus::COMPLETED && $this->isRefusedTestMoney($metadata)) {
            Log::warning("Billing webhook: refused a completed test payment from {$providerName} in production", [
                'provider_payment_id' => $providerPaymentId,
            ]);

            return;
        }

        DB::transaction(function () use ($providerName, $providerPaymentId, $newStatus, $metadata, $amount, $currency, $orderReference, &$completedPaymentId): void {
            $payment = Payment::query()
                ->where('provider_payment_id', $providerPaymentId)
                ->lockForUpdate()
                ->first();

            $matchedByReference = false;

            if ($payment === null && $orderReference !== null && $orderReference !== '') {
                $payment = $this->findByReference($providerName, $orderReference);
                $matchedByReference = $payment !== null;
            }

            if ($payment === null) {
                Log::log($newStatus === PaymentStatus::COMPLETED ? 'error' : 'warning', "Billing webhook: No payment found for provider_payment_id from {$providerName}", [
                    'provider_payment_id' => $providerPaymentId,
                ]);

                return;
            }

            // A completed callback only moves money when it is for exactly what was
            // asked: the same amount in the same currency. A reference match has no
            // other proof of identity, so it must state both.
            if ($newStatus === PaymentStatus::COMPLETED && ! $this->amountMatches($payment, $amount, $currency, $matchedByReference)) {
                Log::warning("Billing webhook: {$providerName} callback disagrees with payment {$payment->id} on amount or currency; nothing settled", [
                    'provider_payment_id' => $providerPaymentId,
                    'expected_amount' => $payment->amount,
                    'received_amount' => $amount,
                    'expected_currency' => $payment->currency,
                    'received_currency' => $currency,
                ]);

                return;
            }

            if ($matchedByReference) {
                $taken = Payment::query()
                    ->where('provider_payment_id', $providerPaymentId)
                    ->where('id', '!=', $payment->id)
                    ->exists();

                if ($taken) {
                    Log::warning("Billing webhook: {$providerName} payment id is already attached to another payment", [
                        'provider_payment_id' => $providerPaymentId,
                    ]);

                    return;
                }

                $session = $payment->provider_payment_id;
                $payment->metadata = array_merge(
                    (array) ($payment->metadata ?? []),
                    $session !== null && $session !== '' ? ['hosted_session_id' => $session] : [],
                );
                $payment->provider_payment_id = $providerPaymentId;
            }

            // Idempotency: terminal-state payments aren't reprocessed.
            if ($payment->status === $newStatus && $payment->status !== PaymentStatus::PENDING) {
                return;
            }

            $payment->status = $newStatus;
            $payment->payment_provider = $payment->payment_provider ?? $providerName;
            $providerRef = $metadata['provider_reference'] ?? $payment->provider_reference;
            $payment->provider_reference = is_string($providerRef) ? $providerRef : $payment->provider_reference;

            $existing = (array) ($payment->metadata ?? []);
            $merged = array_merge($existing, $metadata);

            // What the product wrote when it made the payment is not the provider's to change: a
            // callback's echoed metadata must never alter what is bought or where it is paid.
            foreach (self::PROTECTED_METADATA as $key) {
                if (array_key_exists($key, $existing)) {
                    $merged[$key] = $existing[$key];
                }
            }

            $payment->metadata = $merged;

            if ($newStatus === PaymentStatus::COMPLETED) {
                $payment->paid_at = now();
            } elseif ($newStatus === PaymentStatus::FAILED) {
                $payment->failed_at = now();
            } elseif ($newStatus === PaymentStatus::REFUNDED) {
                $payment->refunded_at = now();
            }

            $payment->save();

            $payment->loadMissing('billable');
            $billable = $payment->billable;

            if ($billable === null) {
                Log::warning("Billing webhook: Payment {$payment->id} has no billable; skipping event dispatch", [
                    'provider' => $providerName,
                ]);

                return;
            }

            if ($newStatus === PaymentStatus::COMPLETED) {
                $completedPaymentId = $payment->id;

                PaymentReceived::dispatch(
                    $payment,
                    $billable,
                    (int) $payment->amount,
                    (string) $payment->currency,
                    $payment->payment_method?->value,
                    $payment->provider_reference,
                );
            } elseif ($newStatus === PaymentStatus::REFUNDED) {
                // A refunded wallet top-up takes its credits back (no-op for any other payment).
                app(WalletTopUpService::class)->reversePayment($payment);
            } elseif ($newStatus === PaymentStatus::FAILED) {
                $failureReasonRaw = $metadata['failure_reason'] ?? 'Webhook reported failure';
                $failureReason = is_string($failureReasonRaw) ? $failureReasonRaw : 'Webhook reported failure';

                PaymentFailed::dispatch(
                    $payment,
                    $billable,
                    (int) $payment->amount,
                    (string) $payment->currency,
                    $failureReason,
                );
            }
        });

        if ($completedPaymentId !== null) {
            $this->onPaymentCompleted($completedPaymentId);
        }
    }

    /**
     * A payment link's pending (or abandoned) row, by the reference it was created
     * with. A completed or refunded row is never rebound to a different payment id.
     */
    protected function findByReference(string $providerName, string $orderReference): ?Payment
    {
        return Payment::query()
            ->where('ulid', $orderReference)
            ->where('payment_provider', $providerName)
            ->whereIn('status', [PaymentStatus::PENDING->value, PaymentStatus::FAILED->value])
            ->lockForUpdate()
            ->first();
    }

    /**
     * Whether a completed callback is for the amount and currency of the payment.
     * With nothing to compare (a provider that does not report them) an id match
     * stands, but a reference match never does.
     */
    protected function amountMatches(Payment $payment, ?int $amount, ?string $currency, bool $requireBoth): bool
    {
        if ($requireBoth && ($amount === null || $currency === null)) {
            return false;
        }

        if ($amount !== null && $amount !== (int) $payment->amount) {
            return false;
        }

        return $currency === null || strcasecmp($currency, (string) $payment->currency) === 0;
    }

    /**
     * Test money is real in no ledger: a callback flagged `is_test` is refused in production.
     *
     * @param  array<string, mixed>  $metadata
     */
    protected function isRefusedTestMoney(array $metadata): bool
    {
        return (bool) config('billing.webhooks.refuse_test_in_production', true)
            && app()->isProduction()
            && filter_var($metadata['is_test'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Post-commit settlement for a completed payment: recalculate the linked
     * invoice's status and advance the next tranche of a split payment.
     */
    protected function onPaymentCompleted(int $paymentId): void
    {
        $payment = Payment::query()->find($paymentId);

        if ($payment === null) {
            return;
        }

        if ($payment->invoice_id !== null) {
            DB::transaction(function () use ($payment): void {
                $invoice = Invoice::query()->lockForUpdate()->find($payment->invoice_id);
                $invoice?->recalculateStatus();

                if ($invoice instanceof Invoice) {
                    app(SubscriptionRecovery::class)->afterInvoicePaid($invoice);
                }
            });
        }

        if (! $payment->isSplit()) {
            return;
        }

        $payment->loadMissing('billable');
        $billable = $payment->billable;

        if ($billable instanceof Model && $billable instanceof BillableInterface) {
            app(SplitPaymentService::class)->advance($payment, $billable);
        }
    }

    /**
     * Normalize a provider's status string to a PaymentStatus. Returns null for
     * non-terminal states (pending, processing).
     */
    public function mapStatus(string $status): ?PaymentStatus
    {
        return match (strtolower($status)) {
            'completed', 'success', 'successful', 'paid', 'confirmed' => PaymentStatus::COMPLETED,
            'failed', 'failure', 'cancelled', 'canceled', 'declined', 'expired' => PaymentStatus::FAILED,
            'refunded', 'reversed' => PaymentStatus::REFUNDED,
            default => null,
        };
    }
}
