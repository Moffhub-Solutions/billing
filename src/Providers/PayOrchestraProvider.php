<?php

declare(strict_types=1);

namespace Moffhub\Billing\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Moffhub\Billing\Contracts\HostedCheckoutProvider;

class PayOrchestraProvider extends BasePaymentProvider implements HostedCheckoutProvider
{
    /** How far a callback's timestamp may be from now before it is refused. */
    private const int CALLBACK_TOLERANCE_SECONDS = 300;

    protected string $baseUrl;

    public function __construct(
        protected string $apiKey = '',
        protected string $orgId = '',
        protected string $webhookSecret = '',
        string $baseUrl = 'https://backbone.payorchestra.com',
        protected int $timeout = 30,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    #[\Override]
    public function getName(): string
    {
        return 'payorchestra';
    }

    #[\Override]
    public function isConfigured(): bool
    {
        return $this->baseUrl !== ''
            && $this->apiKey !== ''
            && $this->orgId !== '';
    }

    /**
     * Create a payment intent in the PayOrchestra backbone.
     *
     * Options:
     *   - channel: string (mpesa|card|bank_transfer|...) — channel hint for routing
     *   - phone: string — required for mobile-money channels
     *   - email: string — required for card channel
     *   - reference: string — your bill/invoice reference
     *   - metadata: array — arbitrary data echoed back in webhooks
     *   - callback_url: string — override default webhook URL
     *   - redirect_url: string - for hosted payment page redirect
     *   - authorization_ref: string - a reusable card authorization from an earlier
     *     payment (webhook metadata.reusable_authorization.authorization_code); charges
     *     that card without the payer present. Needs `email`, the one it was saved under.
     */
    #[\Override]
    public function charge(int $amount, string $currency, array $options = []): array
    {
        $this->logRequest('POST', '/api/v1/client/payment-intents', $this->scrubSensitiveData([
            'amount' => $amount,
            'currency' => $currency,
            'channel' => $this->optionNullableString($options, 'channel'),
        ]));

        $payload = array_filter([
            'amount' => $amount,
            'currency' => $currency,
            'reference' => $this->optionNullableString($options, 'reference'),
            'metadata' => $this->optionArray($options, 'metadata'),
            'callback_url' => $this->optionString($options, 'callback_url', $this->defaultCallbackUrl() ?? ''),
            'channel' => $this->optionNullableString($options, 'channel'),
            'payer_phone' => $this->optionNullableString($options, 'phone'),
            'payer_email' => $this->optionNullableString($options, 'email'),
            'redirect_url' => $this->optionNullableString($options, 'redirect_url'),
            'authorization_ref' => $this->optionNullableString($options, 'authorization_ref'),
            // A card payer is redirected straight away, so the backbone must
            // have the provider's checkout page ready in this response.
            'wait_for_checkout' => $this->redirectsPayer($options) ? true : null,
        ], fn ($v) => $v !== null && $v !== '');

        $response = $this->client()->post('/api/v1/client/payment-intents', $payload);

        if ($response->failed()) {
            return [
                'success' => false,
                'provider_payment_id' => null,
                'provider_reference' => null,
                'status' => 'failed',
                'metadata' => [
                    'error' => $this->jsonString($response, 'error.message', 'PayOrchestra request failed'),
                    'code' => $this->jsonNullableString($response, 'error.code'),
                    'http_status' => $response->status(),
                ],
            ];
        }

        $status = $this->mapStatus($this->statusOf($response, 'pending'));
        $checkoutUrl = $this->jsonNullableString($response, 'data.checkout_url');

        // The backbone refused it outright (no connector, declined saved card).
        // Callers branch on `success`, so a dead payment must not read as one.
        if ($status === 'failed') {
            return [
                'success' => false,
                'provider_payment_id' => $this->jsonNullableString($response, 'data.id'),
                'provider_reference' => $this->referenceOf($response),
                'status' => 'failed',
                'metadata' => [
                    'error' => $this->jsonString($response, 'data.failure_reason', 'PayOrchestra could not take the payment'),
                    'message' => $this->jsonString($response, 'data.failure_reason', 'PayOrchestra could not take the payment'),
                ],
            ];
        }

        return [
            'success' => true,
            'provider_payment_id' => $this->jsonNullableString($response, 'data.id'),
            'provider_reference' => $this->referenceOf($response),
            'status' => $status,
            'metadata' => [
                'channel' => $this->jsonNullableString($response, 'data.channel'),
                'checkout_url' => $checkoutUrl,
                // The key every redirecting caller already reads from the other
                // drivers, so switching driver needs no change at the call site.
                'authorization_url' => $checkoutUrl,
                'hosted_payment_url' => $this->jsonNullableString($response, 'data.hosted_payment_url'),
            ],
        ];
    }

    #[\Override]
    public function refund(string $providerPaymentId, ?int $amount = null, array $options = []): array
    {
        $payload = array_filter([
            'amount' => $amount,
            'reason' => $this->optionNullableString($options, 'reason'),
        ], fn ($v) => $v !== null);

        $response = $this->client()
            ->post("/api/v1/client/payment-intents/{$providerPaymentId}/refund", $payload);

        if ($response->failed()) {
            return [
                'success' => false,
                'provider_refund_id' => null,
                'status' => 'failed',
                'metadata' => [
                    'error' => $this->jsonString($response, 'error.message', 'PayOrchestra refund failed'),
                ],
            ];
        }

        $metadata = $this->jsonArray($response, 'data');
        /** @var array<string, mixed> $metadataTyped */
        $metadataTyped = [];
        foreach ($metadata as $k => $v) {
            if (is_string($k)) {
                $metadataTyped[$k] = $v;
            }
        }

        return [
            'success' => true,
            'provider_refund_id' => $this->jsonNullableString($response, 'data.id'),
            'status' => $this->mapStatus($this->statusOf($response, 'pending')),
            'metadata' => $metadataTyped,
        ];
    }

    #[\Override]
    public function getPaymentStatus(string $providerPaymentId): string
    {
        $response = $this->client()->get("/api/v1/client/payment-intents/{$providerPaymentId}");

        if ($response->failed()) {
            return 'unknown';
        }

        return $this->mapStatus($this->statusOf($response, 'unknown'));
    }

    #[\Override]
    public function verifyWebhook(Request $request): bool
    {
        $signatureRaw = $request->header('X-PayOrchestra-Signature');
        $signature = is_string($signatureRaw) ? $signatureRaw : '';
        $previousRaw = $request->header('X-PayOrchestra-Signature-Previous');
        $previous = is_string($previousRaw) ? $previousRaw : '';
        $timestampRaw = $request->header('X-PayOrchestra-Timestamp');
        $timestamp = is_string($timestampRaw) ? $timestampRaw : '';

        if ($signature === '' && $previous === '') {
            return false;
        }

        // Reject if no webhook secret is configured. We deliberately do NOT fall
        // back to the API key — using the API key as the HMAC secret would mean
        // a leaked API key (which travels in every outbound request) could be
        // used to forge inbound webhooks.
        if ($this->webhookSecret === '') {
            return false;
        }

        // The signature covers "{timestamp}.{raw body}", so a captured delivery
        // cannot be replayed later: the timestamp must be a recent unix time.
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::CALLBACK_TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $this->webhookSecret);

        // During a secret rotation the backbone also sends the signature made
        // with the previous secret; either one proves the sender.
        foreach ([$signature, $previous] as $candidate) {
            if ($candidate !== '' && hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }

    #[\Override]
    public function parseWebhook(Request $request): array
    {
        $eventRaw = $request->input('event', 'payment_intent.updated');
        $event = is_string($eventRaw) ? $eventRaw : 'payment_intent.updated';

        $dataRaw = $request->input('data', []);
        $data = is_array($dataRaw) ? $dataRaw : [];

        $statusValue = $data['status'] ?? '';
        $status = is_string($statusValue) ? $statusValue : '';

        $amountValue = $data['amount'] ?? null;
        $amount = is_numeric($amountValue) ? (int) $amountValue : null;

        $metadataRaw = $data['metadata'] ?? [];
        $metadata = is_array($metadataRaw) ? $metadataRaw : [];

        return [
            'event' => $event,
            'provider_payment_id' => isset($data['id']) && is_string($data['id']) ? $data['id'] : null,
            'provider_reference' => isset($data['reference_code']) && is_string($data['reference_code']) ? $data['reference_code'] : null,
            'status' => $this->mapStatus($status),
            'amount' => $amount,
            'currency' => isset($data['currency']) && is_string($data['currency']) ? $data['currency'] : null,
            'metadata' => array_merge(
                $metadata,
                [
                    'provider_reference' => $data['reference_code'] ?? null,
                    'channel' => $data['channel'] ?? null,
                    'paid_at' => $data['paid_at'] ?? null,
                    'failure_reason' => $data['failure_reason'] ?? null,
                    // The product's own order reference, so the callback can be matched to
                    // the order without our payment id. A hosted payment link carries the
                    // reference the product sent in the session metadata (the backbone's own
                    // `reference` is then derived from the session slug); a direct payment
                    // intent carries it as `reference`.
                    'order_reference' => $this->orderReference($data, $metadata),
                    // Test money must never be mistaken for a real payment.
                    'is_test' => (bool) ($data['is_test'] ?? false),
                ],
            ),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $metadata
     */
    protected function orderReference(array $data, array $metadata): ?string
    {
        foreach ([$metadata['reference'] ?? null, $data['reference'] ?? null] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Create a hosted payment session.
     *
     * Returns a URL to redirect the payer to PayOrchestra's hosted checkout.
     *
     * @param  array<string, mixed>  $options
     * @return array{success: bool, session_url: string|null, session_id: string|null, expires_at: string|null, error?: string}
     */
    #[\Override]
    public function createHostedSession(int $amount, string $currency, array $options = []): array
    {
        $payload = array_filter([
            'amount' => $amount,
            'currency' => $currency,
            'reference' => $this->optionNullableString($options, 'reference'),
            'description' => $this->optionNullableString($options, 'description'),
            'payer_name' => $this->optionNullableString($options, 'payer_name'),
            'payer_email' => $this->optionNullableString($options, 'payer_email'),
            'payer_phone' => $this->optionNullableString($options, 'payer_phone'),
            'success_url' => $this->optionNullableString($options, 'success_url'),
            'cancel_url' => $this->optionNullableString($options, 'cancel_url'),
            'metadata' => $this->optionArray($options, 'metadata'),
            // Without this the backbone has nowhere to report the result, and
            // the product never learns a hosted payment finished.
            'callback_url' => $this->optionString($options, 'callback_url', $this->defaultCallbackUrl() ?? ''),
        ], fn ($v) => $v !== null && $v !== '');

        $response = $this->client()->post('/api/v1/client/hosted-payments/sessions', $payload);

        if ($response->failed()) {
            return [
                'success' => false,
                'session_url' => null,
                'session_id' => null,
                'expires_at' => null,
                'error' => $this->jsonString($response, 'error.message', 'PayOrchestra hosted session failed'),
            ];
        }

        return [
            'success' => true,
            'session_url' => $this->jsonNullableString($response, 'data.payment_url'),
            'session_id' => $this->jsonNullableString($response, 'data.id'),
            'expires_at' => $this->jsonNullableString($response, 'data.expires_at'),
        ];
    }

    /**
     * List the active payment connectors installed for this organization.
     *
     * @return array<int, array{slug: string, name: string, channels: array<int, string>, health: string}>
     */
    public function availableChannels(): array
    {
        $response = $this->client()->get('/api/v1/client/connectors/installed');

        if ($response->failed()) {
            return [];
        }

        $connectors = $this->jsonArray($response, 'data');

        $result = [];
        foreach ($connectors as $c) {
            if (! is_array($c)) {
                continue;
            }
            if (($c['status'] ?? null) !== 'active') {
                continue;
            }

            $channelsRaw = $c['supported_channels'] ?? [];
            $channels = [];
            if (is_array($channelsRaw)) {
                foreach ($channelsRaw as $channel) {
                    if (is_string($channel)) {
                        $channels[] = $channel;
                    }
                }
            }

            $result[] = [
                'slug' => isset($c['slug']) && is_string($c['slug']) ? $c['slug'] : '',
                'name' => isset($c['name']) && is_string($c['name']) ? $c['name'] : '',
                'channels' => $channels,
                'health' => isset($c['health_status']) && is_string($c['health_status']) ? $c['health_status'] : 'unknown',
            ];
        }

        return $result;
    }

    /**
     * Query the PayOrchestra ledger for settlement data.
     *
     * @param  array<string, mixed>  $filters
     * @return array<array-key, mixed>
     */
    public function settlements(array $filters = []): array
    {
        $response = $this->client()->get('/api/v1/client/settlements', $filters);

        return $response->successful() ? $this->jsonArray($response, 'data') : [];
    }

    /**
     * Whether the payer is about to be sent to a provider page.
     *
     * Card, or no channel and no phone to prompt (so card is the only thing
     * left). Mobile-money prompts happen on the handset and need no URL.
     *
     * @param  array<string, mixed>  $options
     */
    protected function redirectsPayer(array $options): bool
    {
        $channel = $this->optionNullableString($options, 'channel');

        if ($channel !== null) {
            return $channel === 'card';
        }

        return $this->optionNullableString($options, 'phone') === null;
    }

    protected function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->apiKey)
            ->withHeaders([
                'X-Organization-Id' => $this->orgId,
                'Accept' => 'application/json',
            ])
            ->timeout($this->timeout);
    }

    protected function mapStatus(string $status): string
    {
        return match (strtolower($status)) {
            'created', 'validated', 'routed', 'pending', 'processing', 'requires_action' => 'pending',
            'completed', 'settled', 'success', 'successful' => 'completed',
            'failed', 'expired', 'cancelled', 'canceled', 'declined' => 'failed',
            'refunded', 'partially_refunded', 'reversed' => 'refunded',
            default => $status === '' ? 'unknown' : $status,
        };
    }

    /**
     * The payment's status in an API answer.
     *
     * A payment read from the backbone carries its status as an object
     * (`{value, label, color}`), while a signed callback carries the plain
     * string. Reading only a string made every status look unknown, and a
     * payment the backbone had failed look pending.
     */
    protected function statusOf(Response $response, string $default): string
    {
        $value = $response->json('data.status');

        if (is_array($value)) {
            $value = $value['value'] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * The backbone's own reference for the payment. The signed callback calls it
     * `reference_code`; the payment API has called it `reference_number`.
     */
    protected function referenceOf(Response $response): ?string
    {
        return $this->jsonNullableString($response, 'data.reference_code')
            ?? $this->jsonNullableString($response, 'data.reference_number');
    }

    protected function defaultCallbackUrl(): ?string
    {
        $router = app('router');

        return $router->has('billing.webhooks.payorchestra')
            ? route('billing.webhooks.payorchestra')
            : null;
    }
}
