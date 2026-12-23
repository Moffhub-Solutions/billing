<?php

declare(strict_types=1);

namespace Moffhub\Billing\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Moffhub\Billing\Providers\Concerns\DeterministicSandbox;
use Moffhub\Billing\Providers\Support\UnionPayMapper;

/**
 * China UnionPay card acceptance through a Kenyan acquirer's hosted checkout
 * (KCB, Equity, Absa, Pesapoint Interswitch or another), as a documented
 * adapter. See Support\UnionPayMapper for who carries UnionPay in Kenya and
 * the research URLs, and for the single place to change at onboarding.
 *
 * STATUS: GENERIC CONTRACT, never run against an acquirer.
 *   POST {base_url}/v1/orders   create (JSON, X-Signature = hex HMAC-SHA256 of the body)
 *   GET  {base_url}/v1/orders/{id}  status
 *   notification: X-Signature = hex HMAC-SHA256 of the exact body, verified
 *   with signing_secret (a valid signature settles inline; anything else is
 *   confirmed through getPaymentStatus() by the package's WebhookController).
 * Needs an acquirer merchant agreement with UnionPay enabled, the acquirer's
 * API host (base_url), merchant_id and a signing_secret. No refunds here:
 * UnionPay refunds go through the acquirer's merchant portal; refund() fails
 * closed. Drivers: `sandbox` (deterministic, no network) or `live`.
 */
class UnionPayProvider extends BasePaymentProvider
{
    use DeterministicSandbox;

    public function __construct(
        protected string $baseUrl = '',
        protected string $merchantId = '',
        protected string $signingSecret = '',
        protected string $acquirer = 'other',
        protected string $driver = 'live',
        protected string $callbackUrl = '',
    ) {}

    /**
     * Options: reference (order reference, 1 to 64 chars), return_url
     * (required), notification_url, name, sandbox_outcome. metadata.checkout_url
     * is where the payer is sent.
     */
    #[\Override]
    public function charge(int $amount, string $currency, array $options = []): array
    {
        $reference = $this->optionString($options, 'reference');
        $currency = $currency !== '' ? strtoupper($currency) : 'KES';
        $returnUrl = $this->optionString($options, 'return_url');

        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $reference) !== 1) {
            return $this->chargeFailure('A reference of 1 to 64 letters, digits, dot or dash is required.');
        }

        if ($amount <= 0 || ! in_array($currency, ['KES', 'USD'], true)) {
            return $this->chargeFailure('The amount must be positive and in KES or USD.');
        }

        if (preg_match('~^https?://[^\s/]+~i', $returnUrl) !== 1) {
            return $this->chargeFailure('A return_url is required to send the payer back after paying.');
        }

        if ($this->isSandbox()) {
            if ($this->sandboxBlocked()) {
                return $this->chargeFailure('The UnionPay sandbox is disabled when APP_ENV is production.');
            }

            $id = $this->sandboxId('UPI', $reference, $this->sandboxOutcome($options));

            return [
                'success' => true,
                'provider_payment_id' => $id,
                'provider_reference' => $reference,
                'status' => 'pending',
                'metadata' => ['sandbox' => true, 'order_id' => $id, 'checkout_url' => 'https://sandbox.invalid/unionpay/checkout/'.$id, 'card_scheme' => 'unionpay'],
            ];
        }

        $body = UnionPayMapper::orderBody($this->merchantId, $reference, $amount, $currency, $returnUrl, $this->optionString($options, 'notification_url', $this->callbackUrl), $this->optionNullableString($options, 'name'));
        $this->logRequest('POST', $this->url('v1/orders'), $body);

        $response = $this->http($body)->post($this->url('v1/orders'), $body);
        $read = UnionPayMapper::read($this->asArray($response->json()));

        if (! $response->successful() || $read['order_id'] === null || $read['checkout_url'] === null) {
            return $this->chargeFailure('The acquirer did not return an order id and checkout URL.', ['status_code' => $response->status()]);
        }

        return [
            'success' => true,
            'provider_payment_id' => $read['order_id'],
            'provider_reference' => $reference,
            'status' => 'pending',
            'metadata' => ['order_id' => $read['order_id'], 'checkout_url' => $read['checkout_url'], 'card_scheme' => 'unionpay', 'acquirer' => $this->acquirer],
        ];
    }

    #[\Override]
    public function refund(string $providerPaymentId, ?int $amount = null, array $options = []): array
    {
        return $this->refundFailure('UnionPay refunds are made in the acquirer merchant portal; the generic acquirer contract has no refund call.');
    }

    #[\Override]
    public function getPaymentStatus(string $providerPaymentId): string
    {
        if ($this->isSandbox()) {
            return $this->sandboxStatus($providerPaymentId) ?? 'pending';
        }

        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $providerPaymentId) !== 1) {
            return 'unknown';
        }

        $response = $this->http([])->get($this->url('v1/orders/'.rawurlencode($providerPaymentId)));

        return $response->successful() ? UnionPayMapper::state(UnionPayMapper::read($this->asArray($response->json()))['status']) : 'pending';
    }

    #[\Override]
    public function verifyWebhook(Request $request): bool
    {
        $signature = strtolower(trim((string) $request->header('X-Signature', '')));

        if ($this->signingSecret === '' || $signature === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $request->getContent(), $this->signingSecret), $signature);
    }

    #[\Override]
    public function parseWebhook(Request $request): array
    {
        $read = UnionPayMapper::read($request->all());
        $status = UnionPayMapper::state($read['status']);

        return [
            'event' => $status === 'completed' ? 'payment.completed' : 'payment.failed',
            'provider_payment_id' => $read['order_id'],
            'status' => $status,
            'amount' => $read['amount'],
            'currency' => $read['currency'] ?? 'KES',
            'metadata' => ['order_ref' => $read['order_ref'], 'reason' => $read['reason'], 'card_scheme' => 'unionpay'],
        ];
    }

    #[\Override]
    public function isConfigured(): bool
    {
        if ($this->isSandbox()) {
            return true;
        }

        return preg_match('~^https://[^\s/]+~i', $this->baseUrl) === 1 && $this->merchantId !== '' && $this->signingSecret !== '';
    }

    #[\Override]
    public function getName(): string
    {
        return 'unionpay';
    }

    /**
     * @param  array<string, mixed>  $body  signed when not empty
     */
    protected function http(array $body): PendingRequest
    {
        $headers = ['X-Merchant-Id' => $this->merchantId];

        if ($body !== []) {
            $headers['X-Signature'] = hash_hmac('sha256', (string) json_encode($body), $this->signingSecret);
        }

        return Http::acceptJson()->withHeaders($headers)->timeout(20);
    }

    protected function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.$path;
    }
}
