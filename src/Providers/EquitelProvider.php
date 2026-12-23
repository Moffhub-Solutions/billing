<?php

declare(strict_types=1);

namespace Moffhub\Billing\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Moffhub\Billing\Providers\Concerns\DeterministicSandbox;
use Moffhub\Billing\Providers\Support\EquitelMapper;

/**
 * Equitel (Equity's mobile wallet) collections through Equity's Jenga API,
 * https://developer.jengaapi.io (hosts: UAT https://uat.finserve.africa,
 * production https://api.finserve.africa).
 *
 * Reuses JengaProvider's merchant credentials, RSA signing and phone
 * formatting; adds the telco wallet push, a status query and a callback reader.
 *
 * STATUS: CONTRACT ASSUMED, never run against Equity. The Jenga portal is a
 * rendered site that could not be read automatically, so every request and
 * answer shape lives in Support\EquitelMapper (the one class to change at
 * onboarding). Needs a Jenga merchant account: merchant_code, consumer_secret,
 * api_key, a collection account_number, a registered RSA private key.
 * Payouts are not implemented; refund() fails closed.
 *
 * Trust model: a callback is a hint. verifyWebhook() is always false so the
 * package's WebhookController confirms through getPaymentStatus() before
 * anything settles.
 *
 * Drivers: `sandbox` (deterministic, no network) or `live`.
 */
class EquitelProvider extends JengaProvider
{
    use DeterministicSandbox;

    public function __construct(
        string $apiKey,
        string $merchantCode,
        string $consumerSecret,
        protected string $accountNumber = '',
        protected string $merchantName = '',
        ?string $privateKeyPath = null,
        protected string $driver = 'live',
        string $environment = 'sandbox',
        string $callbackUrl = '',
        ?string $baseUrl = null,
    ) {
        parent::__construct($apiKey, $merchantCode, $consumerSecret, $privateKeyPath, $environment, $callbackUrl, $baseUrl);
    }

    #[\Override]
    public function charge(int $amount, string $currency, array $options = []): array
    {
        $reference = $this->optionString($options, 'reference');
        $phone = $this->optionNullableString($options, 'phone');

        if (preg_match('/^[A-Za-z0-9._-]{1,50}$/', $reference) !== 1) {
            return $this->chargeFailure('A reference of 1 to 50 letters, digits, dot or dash is required.');
        }

        if ($phone === null || preg_match('/^254\d{9}$/', $this->formatPhone($phone)) !== 1) {
            return $this->chargeFailure('A valid Kenyan Equitel phone number is required.');
        }

        if (($currency !== '' && strtoupper($currency) !== 'KES') || $amount <= 0) {
            return $this->chargeFailure('Equitel takes positive KES amounts only.');
        }

        if ($this->isSandbox()) {
            if ($this->sandboxBlocked()) {
                return $this->chargeFailure('The Equitel sandbox is disabled when APP_ENV is production.');
            }

            $id = $this->sandboxId('EQT', $reference, $this->sandboxOutcome($options));

            return ['success' => true, 'provider_payment_id' => $id, 'provider_reference' => $reference, 'status' => 'pending', 'metadata' => ['sandbox' => true]];
        }

        $msisdn = $this->formatPhone($phone);
        $callback = $this->optionString($options, 'callback_url', $this->callbackUrl);
        $body = EquitelMapper::pushBody($this->accountNumber, $this->merchantName, $reference, $amount, $msisdn, $callback);
        $headers = [];
        $signature = $this->signRequest(EquitelMapper::pushSignatureString($this->accountNumber, $reference, $msisdn, number_format($amount / 100, 2, '.', '')));

        if ($signature !== '') {
            $headers['signature'] = $signature;
        }

        $this->logRequest('POST', $this->baseUrl.EquitelMapper::PUSH_PATH, $body);

        $response = Http::withToken($this->getAccessToken())->withHeaders($headers)->acceptJson()->post($this->baseUrl.EquitelMapper::PUSH_PATH, $body);
        $data = $this->stringKeyed($this->asArray($response->json()));
        $accepted = $response->successful() && EquitelMapper::accepted($data);

        return [
            'success' => $accepted,
            'provider_payment_id' => $accepted ? (EquitelMapper::transactionId($data) ?? $reference) : null,
            'provider_reference' => $reference,
            'status' => $accepted ? 'pending' : 'failed',
            'metadata' => $data,
        ];
    }

    #[\Override]
    public function refund(string $providerPaymentId, ?int $amount = null, array $options = []): array
    {
        return $this->refundFailure('Equitel refunds are not implemented. Pay the customer back through the bank or the Jenga remittance API.');
    }

    #[\Override]
    public function getPaymentStatus(string $providerPaymentId): string
    {
        if ($this->isSandbox()) {
            return $this->sandboxStatus($providerPaymentId) ?? 'pending';
        }

        $response = Http::withToken($this->getAccessToken())->acceptJson()->get($this->baseUrl.EquitelMapper::STATUS_PATH.rawurlencode($providerPaymentId));

        if (! $response->successful()) {
            return 'pending';
        }

        return EquitelMapper::state(EquitelMapper::read($this->stringKeyed($this->asArray($response->json())))['status']);
    }

    #[\Override]
    public function verifyWebhook(Request $request): bool
    {
        return false;
    }

    #[\Override]
    public function parseWebhook(Request $request): array
    {
        $read = EquitelMapper::read($request->all());
        $status = EquitelMapper::state($read['status']);

        return [
            'event' => $status === 'completed' ? 'payment.completed' : 'payment.failed',
            'provider_payment_id' => $read['id'] ?? $read['reference'],
            'status' => $status,
            'amount' => $read['amount'],
            'currency' => $read['currency'] ?? 'KES',
            'metadata' => ['reference' => $read['reference'], 'message' => $read['message'], 'hint_only' => true],
        ];
    }

    #[\Override]
    public function isConfigured(): bool
    {
        if ($this->isSandbox()) {
            return true;
        }

        return $this->apiKey !== '' && $this->consumerSecret !== '' && $this->merchantCode !== '' && $this->accountNumber !== '';
    }

    #[\Override]
    public function getName(): string
    {
        return 'equitel';
    }

    #[\Override]
    public function getAccessToken(): string
    {
        /** @var string $token */
        $token = Cache::remember('billing:equitel:token:'.$this->merchantCode, 3300, function (): string {
            $response = Http::withHeaders(['Api-Key' => $this->apiKey])->acceptJson()->post($this->baseUrl.EquitelMapper::TOKEN_PATH, [
                'merchantCode' => $this->merchantCode,
                'consumerSecret' => $this->consumerSecret,
            ]);
            $token = $response->json('accessToken') ?? $response->json('access_token');

            return is_string($token) ? $token : '';
        });

        return $token;
    }

    #[\Override]
    protected function resolveBaseUrl(): string
    {
        return $this->environment === 'production' ? 'https://api.finserve.africa' : 'https://uat.finserve.africa';
    }
}
