<?php

declare(strict_types=1);

namespace Moffhub\Billing\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Moffhub\Billing\Providers\Concerns\DeterministicSandbox;
use Moffhub\Billing\Providers\Support\PesaflowSignature;

/**
 * eCitizen payments through Pesaflow (Kenya's government payment gateway), so
 * eCitizen can be the sole collector for services a county has onboarded.
 *
 * Source: Pesaflow Integration Specification v1.5.0 (4 August 2023),
 * https://nsdcc.go.ke/wp-content/uploads/2025/12/PAYMENT-INTEGRATION-API-DOC.pdf
 * Hosts: test https://test.pesaflow.com; production is issued at onboarding
 * (assumed https://pesaflow.ecitizen.go.ke, override with base_url).
 *
 * PUBLISHED and implemented: token (POST /api/oauth/generate/token), create
 * invoice (POST /api/invoice/create, Bearer), the iframe v2.1 checkout form
 * with its secureHash, the IPN field names and the signed status query
 * (GET /api/invoice/payment/status).
 *
 * NOT published (ASSUMED, isolated in the readStatus() and invoiceLink()
 * helpers and in PesaflowSignature::notificationString()): the create-invoice
 * response shape (invoice_number, invoice_link), the status answer body
 * (status, amount_paid, client_invoice_ref), the IPN token_hash formula, any
 * settlement API. NO refunds: the specification has no refund call, so
 * refund() always answers "not supported" and a refund of an eCitizen payment
 * is raised with the eCitizen Directorate and recorded by the host app.
 *
 * Trust model: an IPN is only a hint. verifyWebhook() returns false unless
 * `notification_auth` is `token_hash` and the hash is valid; the package's
 * WebhookController then confirms through getPaymentStatus(), the signed
 * status API, before anything settles. The provider payment id is the
 * Pesaflow invoice number.
 *
 * Drivers: `sandbox` (deterministic, no network, see DeterministicSandbox) or
 * `live`. Needs from eCitizen onboarding: api_client_id, secret, key,
 * service_id, consumer_key and consumer_secret.
 */
class PesaflowProvider extends BasePaymentProvider
{
    use DeterministicSandbox;

    public const PAID = ['settled', 'paid', 'completed'];

    public const FAILED = ['failed', 'cancelled', 'canceled', 'expired', 'rejected'];

    protected string $baseUrl;

    public function __construct(
        protected string $apiClientId,
        protected string $secret,
        protected string $key,
        protected string $serviceId,
        protected string $consumerKey,
        protected string $consumerSecret,
        protected string $driver = 'live',
        protected string $environment = 'sandbox',
        protected string $callbackUrl = '',
        protected string $notificationAuth = 'status_api',
        ?string $baseUrl = null,
    ) {
        $this->baseUrl = rtrim($baseUrl ?? ($environment === 'production' ? 'https://pesaflow.ecitizen.go.ke' : 'https://test.pesaflow.com'), '/');
    }

    // ─── PaymentProviderInterface ──────────────────────────────────────

    /**
     * Create the Pesaflow invoice for a bill. Options: reference (the bill
     * reference, becomes client_invoice_ref), return_url (required, where the
     * payer lands), notification_url, phone, name, id_number, email,
     * description, sandbox_outcome. metadata.checkout_form is the signed
     * iframe v2.1 form (POST `fields` to `action`); metadata.checkout_url is
     * Pesaflow's own invoice link when it returns one.
     */
    #[\Override]
    public function charge(int $amount, string $currency, array $options = []): array
    {
        $reference = $this->optionString($options, 'reference');
        $currency = $currency !== '' ? strtoupper($currency) : 'KES';

        if ($reference === '' || strlen($reference) > 64) {
            return $this->chargeFailure('A reference of 1 to 64 characters is required as the eCitizen invoice reference.');
        }

        if (! in_array($currency, ['KES', 'USD'], true) || $amount <= 0) {
            return $this->chargeFailure('eCitizen takes positive KES or USD amounts only.');
        }

        $returnUrl = $this->optionString($options, 'return_url');
        if (preg_match('~^https?://[^\s/]+~i', $returnUrl) !== 1) {
            return $this->chargeFailure('A return_url is required to send the payer back after paying.');
        }

        $major = number_format($amount / 100, 2, '.', '');
        $description = substr($this->optionString($options, 'description', 'Payment '.$reference), 0, 100);
        $name = $this->optionString($options, 'name', 'Citizen');
        $idNumber = $this->optionString($options, 'id_number', $this->optionString($options, 'phone'));
        $notificationUrl = $this->optionString($options, 'notification_url', $this->callbackUrl);
        $form = $this->checkoutForm($reference, $major, $currency, $description, $name, $idNumber, $returnUrl, $notificationUrl, $this->optionString($options, 'phone'), $this->optionString($options, 'email'));

        if ($this->isSandbox()) {
            if ($this->sandboxBlocked()) {
                return $this->chargeFailure('The Pesaflow sandbox is disabled when APP_ENV is production.');
            }

            $invoice = $this->sandboxId('PF', $reference, $this->sandboxOutcome($options));

            return [
                'success' => true,
                'provider_payment_id' => $invoice,
                'provider_reference' => $reference,
                'status' => 'pending',
                'metadata' => ['sandbox' => true, 'invoice_number' => $invoice, 'client_invoice_ref' => $reference, 'checkout_form' => $form],
            ];
        }

        $payload = [
            'account_id' => $this->serviceId,
            'amount_expected' => $major,
            'amount_net' => $major,
            'amount_settled_offline' => '0',
            'callback_url' => $returnUrl,
            'client_invoice_ref' => $reference,
            'commission' => '0',
            'currency' => $currency,
            'email' => $this->optionString($options, 'email'),
            'format' => 'json',
            'id_number' => $idNumber,
            'items' => [[
                'account_id' => $this->serviceId,
                'desc' => $description,
                'item_ref' => $reference,
                'price' => $major,
                'quantity' => '1',
                'require_settlement' => 'true',
                'currency' => $currency,
            ]],
            'msisdn' => $this->optionString($options, 'phone'),
            'name' => $name,
            'notification_url' => $notificationUrl,
        ];

        $this->logRequest('POST', $this->baseUrl.'/api/invoice/create', $payload);

        // Creating an invoice moves no money, so a failure here is safe to report.
        $response = Http::withToken($this->getAccessToken())->acceptJson()->post($this->baseUrl.'/api/invoice/create', $payload);
        $data = $this->asArray($response->json());
        $invoice = $this->firstString($data, ['invoice_number', 'data.invoice_number', 'ref_no']);

        if (! $response->successful() || $invoice === null) {
            return $this->chargeFailure('Pesaflow did not return an invoice number.', ['response' => $data]);
        }

        return [
            'success' => true,
            'provider_payment_id' => $invoice,
            'provider_reference' => $reference,
            'status' => 'pending',
            'metadata' => [
                'invoice_number' => $invoice,
                'client_invoice_ref' => $reference,
                'checkout_url' => $this->invoiceLink($data),
                'checkout_form' => $form,
            ],
        ];
    }

    /** The spec has no refund call. Never pretends otherwise. */
    #[\Override]
    public function refund(string $providerPaymentId, ?int $amount = null, array $options = []): array
    {
        return $this->refundFailure('Pesaflow v1.5.0 has no refund call. Raise the refund with the eCitizen Directorate and record it manually.');
    }

    /** The signed status query: the only evidence of money received. */
    #[\Override]
    public function getPaymentStatus(string $providerPaymentId): string
    {
        return $this->readStatus($providerPaymentId)['status'];
    }

    #[\Override]
    public function verifyWebhook(Request $request): bool
    {
        if ($this->notificationAuth !== 'token_hash') {
            return false;
        }

        $data = $request->all();
        $string = PesaflowSignature::notificationString(
            $this->apiClientId,
            $this->scalar($data['invoice_number'] ?? null) ?? '',
            $this->scalar($data['client_invoice_ref'] ?? null) ?? '',
            $this->scalar($data['last_payment_amount'] ?? $data['amount_paid'] ?? null) ?? '',
            $this->scalar($data['currency'] ?? null) ?? 'KES',
            $this->scalar($data['status'] ?? null) ?? '',
            $this->secret,
        );

        return PesaflowSignature::verify($string, $this->key, $this->scalar($data['token_hash'] ?? null) ?? '');
    }

    #[\Override]
    public function parseWebhook(Request $request): array
    {
        $data = $request->all();
        $status = strtolower($this->scalar($data['status'] ?? null) ?? '');
        $paid = in_array($status, self::PAID, true);
        $amount = $this->scalar($data['last_payment_amount'] ?? $data['amount_paid'] ?? null);

        return [
            'event' => $paid ? 'payment.completed' : 'payment.failed',
            'provider_payment_id' => $this->scalar($data['invoice_number'] ?? null),
            'status' => $paid ? 'completed' : (in_array($status, self::FAILED, true) ? 'failed' : 'pending'),
            'amount' => is_numeric($amount) ? (int) round((float) $amount * 100) : null,
            'currency' => $this->scalar($data['currency'] ?? null) ?? 'KES',
            'metadata' => [
                'client_invoice_ref' => $this->scalar($data['client_invoice_ref'] ?? null),
                'payment_reference' => $this->scalar($data['payment_reference'] ?? $data['payment_ref'] ?? null),
                'payment_channel' => $this->scalar($data['payment_channel'] ?? null),
                'hint_only' => true,
            ],
        ];
    }

    #[\Override]
    public function isConfigured(): bool
    {
        if ($this->isSandbox()) {
            return true;
        }

        return $this->apiClientId !== '' && $this->secret !== '' && $this->key !== ''
            && $this->serviceId !== '' && $this->consumerKey !== '' && $this->consumerSecret !== '';
    }

    #[\Override]
    public function getName(): string
    {
        return 'pesaflow';
    }

    // ─── OAuth and status ──────────────────────────────────────────────

    public function getAccessToken(): string
    {
        /** @var string $token */
        $token = Cache::remember('billing:pesaflow:token:'.$this->consumerKey, 240, function (): string {
            $response = Http::acceptJson()->post($this->baseUrl.'/api/oauth/generate/token', [
                'key' => $this->consumerKey,
                'secret' => $this->consumerSecret,
            ]);

            return $this->firstString($this->asArray($response->json()), ['token', 'access_token', 'data.token']) ?? '';
        });

        return $token;
    }

    /**
     * The signed status query. ASSUMED answer body: status (settled, paid,
     * partial, failed...), amount_paid, currency, client_invoice_ref. Only
     * this method changes when Pesaflow publishes the body.
     *
     * @return array{status: string, amount: int|null, currency: string|null, reference: string|null, raw: array<string, mixed>}
     */
    public function readStatus(string $invoiceNumber): array
    {
        if ($this->isSandbox()) {
            $status = $this->sandboxStatus($invoiceNumber) ?? 'pending';

            return ['status' => $status, 'amount' => null, 'currency' => 'KES', 'reference' => null, 'raw' => ['sandbox' => true]];
        }

        $response = Http::acceptJson()->get($this->baseUrl.'/api/invoice/payment/status', [
            'api_client_id' => $this->apiClientId,
            'ref_no' => $invoiceNumber,
            'secure_hash' => PesaflowSignature::sign(PesaflowSignature::statusString($this->apiClientId, $invoiceNumber), $this->key),
        ]);
        $raw = $this->stringKeyed($this->asArray($response->json()));

        if (! $response->successful()) {
            return ['status' => 'pending', 'amount' => null, 'currency' => null, 'reference' => null, 'raw' => $raw];
        }

        $word = strtolower($this->firstString($raw, ['status', 'data.status']) ?? '');
        $paid = $this->firstString($raw, ['amount_paid', 'data.amount_paid']);
        $paidMinor = is_numeric($paid) ? (int) round((float) $paid * 100) : null;

        $status = match (true) {
            in_array($word, self::PAID, true) && $paidMinor !== null && $paidMinor > 0 => 'completed',
            in_array($word, self::FAILED, true) => 'failed',
            default => 'pending',
        };

        return [
            'status' => $status,
            'amount' => $paidMinor,
            'currency' => $this->firstString($raw, ['currency', 'data.currency']) ?? 'KES',
            'reference' => $this->firstString($raw, ['client_invoice_ref', 'data.client_invoice_ref']),
            'raw' => $raw,
        ];
    }

    /**
     * The iframe v2.1 checkout form (published): POST `fields` to `action`.
     * The checkout page path is assumed from the spec's iframe v2.1 section.
     *
     * @return array{action: string, fields: array<string, string>}
     */
    public function checkoutForm(string $reference, string $amount, string $currency, string $description, string $name, string $idNumber, string $returnUrl, string $notificationUrl, string $msisdn = '', string $email = ''): array
    {
        $hash = PesaflowSignature::sign(
            PesaflowSignature::checkoutString($this->apiClientId, $amount, $this->serviceId, $idNumber, $currency, $reference, $description, $name, $this->secret),
            $this->key,
        );

        return [
            'action' => $this->baseUrl.'/PaymentAPI/iframev2.1.php',
            'fields' => [
                'apiClientID' => $this->apiClientId,
                'serviceID' => $this->serviceId,
                'billDesc' => $description,
                'currency' => $currency,
                'billRefNumber' => $reference,
                'clientMSISDN' => $msisdn,
                'clientName' => $name,
                'clientIDNumber' => $idNumber,
                'clientEmail' => $email,
                'callBackURLONSuccess' => $returnUrl,
                'amountExpected' => $amount,
                'notificationURL' => $notificationUrl,
                'format' => 'iframe',
                'secureHash' => $hash,
            ],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    protected function invoiceLink(array $data): ?string
    {
        return $this->firstString($data, ['invoice_link', 'data.invoice_link', 'payment_link', 'checkout_url']);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $paths
     */
    protected function firstString(array $data, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = $data;

            foreach (explode('.', $path) as $segment) {
                $value = is_array($value) ? ($value[$segment] ?? null) : null;
            }

            $string = $this->scalar($value);

            if ($string !== null) {
                return $string;
            }
        }

        return null;
    }

    protected function scalar(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
