<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Moffhub\Billing\Providers\PesaflowProvider;
use Moffhub\Billing\Providers\Support\PesaflowSignature;
use Moffhub\Billing\Tests\BaseTestCase;

class PesaflowProviderTest extends BaseTestCase
{
    private function provider(string $driver = 'live', string $auth = 'status_api'): PesaflowProvider
    {
        return new PesaflowProvider(
            apiClientId: 'CLIENT1',
            secret: 'sec',
            key: 'hmackey',
            serviceId: '4455',
            consumerKey: 'ck',
            consumerSecret: 'cs',
            driver: $driver,
            callbackUrl: 'https://example.com/billing/webhooks/pesaflow',
            notificationAuth: $auth,
        );
    }

    /** @return array<string, mixed> */
    private function chargeOptions(): array
    {
        return ['reference' => 'BILL-1', 'return_url' => 'https://county.example/return', 'phone' => '254712345678', 'name' => 'Jane', 'id_number' => '12345678'];
    }

    public function test_signing_matches_the_published_construction(): void
    {
        $expected = base64_encode(hash_hmac('sha256', 'CLIENT1INV-9', 'hmackey'));

        $this->assertSame($expected, PesaflowSignature::sign(PesaflowSignature::statusString('CLIENT1', 'INV-9'), 'hmackey'));
        $this->assertTrue(PesaflowSignature::verify('abc', 'k', PesaflowSignature::sign('abc', 'k')));
        $this->assertFalse(PesaflowSignature::verify('abc', '', PesaflowSignature::sign('abc', '')));
    }

    public function test_charge_creates_the_invoice_and_a_signed_checkout_form(): void
    {
        Cache::flush();
        Http::fake([
            '*/api/oauth/generate/token' => Http::response(['token' => 'bearer']),
            '*/api/invoice/create' => Http::response(['invoice_number' => 'PF123', 'invoice_link' => 'https://pay.example/PF123']),
        ]);

        $result = $this->provider()->charge(250000, 'KES', $this->chargeOptions());

        $this->assertTrue($result['success']);
        $this->assertSame('PF123', $result['provider_payment_id']);
        $this->assertSame('BILL-1', $result['provider_reference']);
        $this->assertSame('https://pay.example/PF123', $result['metadata']['checkout_url']);

        $form = $result['metadata']['checkout_form'];
        $this->assertIsArray($form);
        $this->assertIsString($form['action']);
        $this->assertIsArray($form['fields']);
        $this->assertStringEndsWith('/PaymentAPI/iframev2.1.php', $form['action']);
        $this->assertSame('2500.00', $form['fields']['amountExpected']);
        $expectedHash = PesaflowSignature::sign('CLIENT12500.004455'.'12345678'.'KES'.'BILL-1'.'Payment BILL-1'.'Jane'.'sec', 'hmackey');
        $this->assertSame($expectedHash, $form['fields']['secureHash']);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/api/invoice/create')
            && $r['client_invoice_ref'] === 'BILL-1'
            && $r['amount_expected'] === '2500.00'
            && $r->hasHeader('Authorization', 'Bearer bearer'));
    }

    public function test_charge_validates_input_and_reports_a_missing_invoice(): void
    {
        $this->assertFalse($this->provider()->charge(100, 'KES', ['reference' => '', 'return_url' => 'https://x.example'])['success']);
        $this->assertFalse($this->provider()->charge(100, 'KES', ['reference' => 'B'])['success']);
        $this->assertFalse($this->provider()->charge(100, 'GBP', $this->chargeOptions())['success']);

        Cache::flush();
        Http::fake([
            '*/api/oauth/generate/token' => Http::response(['token' => 'bearer']),
            '*/api/invoice/create' => Http::response(['error' => 'bad'], 422),
        ]);
        $this->assertFalse($this->provider()->charge(100, 'KES', $this->chargeOptions())['success']);
    }

    public function test_refund_is_never_offered(): void
    {
        $result = $this->provider()->refund('PF123', 100);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no refund', json_encode($result['metadata'], JSON_THROW_ON_ERROR));
    }

    public function test_status_is_the_signed_status_query(): void
    {
        Http::fake(['*/api/invoice/payment/status*' => Http::response(['status' => 'settled', 'amount_paid' => '2500.00', 'currency' => 'KES', 'client_invoice_ref' => 'BILL-1'])]);

        $this->assertSame('completed', $this->provider()->getPaymentStatus('PF123'));
        $status = $this->provider()->readStatus('PF123');
        $this->assertSame(250000, $status['amount']);
        $this->assertSame('BILL-1', $status['reference']);

        Http::assertSent(fn ($r) => $r['ref_no'] === 'PF123'
            && $r['api_client_id'] === 'CLIENT1'
            && $r['secure_hash'] === PesaflowSignature::sign('CLIENT1PF123', 'hmackey'));
    }

    public function test_status_pending_partial_failed_and_unreachable(): void
    {
        Http::fake(['*/api/invoice/payment/status*' => Http::sequence()
            ->push(['status' => 'partial', 'amount_paid' => '10.00'])
            ->push(['status' => 'settled', 'amount_paid' => '0'])
            ->push(['status' => 'cancelled'])
            ->push([], 500)]);

        $this->assertSame('pending', $this->provider()->getPaymentStatus('A'));
        $this->assertSame('pending', $this->provider()->getPaymentStatus('A'));
        $this->assertSame('failed', $this->provider()->getPaymentStatus('A'));
        $this->assertSame('pending', $this->provider()->getPaymentStatus('A'));
    }

    public function test_an_ipn_is_a_hint_and_never_verified_by_default(): void
    {
        $request = Request::create('/webhook', 'POST', ['invoice_number' => 'PF123', 'client_invoice_ref' => 'BILL-1', 'status' => 'settled', 'last_payment_amount' => '2500.00', 'currency' => 'KES']);

        $this->assertFalse($this->provider()->verifyWebhook($request));
        $event = $this->provider()->parseWebhook($request);
        $this->assertSame('payment.completed', $event['event']);
        $this->assertSame('PF123', $event['provider_payment_id']);
        $this->assertSame(250000, $event['amount']);
        $this->assertTrue($event['metadata']['hint_only']);
    }

    public function test_token_hash_mode_verifies_the_assumed_signature(): void
    {
        $provider = $this->provider(auth: 'token_hash');
        $data = ['invoice_number' => 'PF123', 'client_invoice_ref' => 'BILL-1', 'status' => 'settled', 'last_payment_amount' => '2500.00', 'currency' => 'KES'];
        $data['token_hash'] = PesaflowSignature::sign(PesaflowSignature::notificationString('CLIENT1', 'PF123', 'BILL-1', '2500.00', 'KES', 'settled', 'sec'), 'hmackey');

        $this->assertTrue($provider->verifyWebhook(Request::create('/w', 'POST', $data)));

        $data['token_hash'] = 'forged';
        $this->assertFalse($provider->verifyWebhook(Request::create('/w', 'POST', $data)));
        unset($data['token_hash']);
        $this->assertFalse($provider->verifyWebhook(Request::create('/w', 'POST', $data)));
    }

    public function test_configuration(): void
    {
        $this->assertTrue($this->provider()->isConfigured());
        $this->assertFalse((new PesaflowProvider('', '', '', '', '', ''))->isConfigured());
        $this->assertSame('pesaflow', $this->provider()->getName());
    }

    public function test_sandbox_runs_the_whole_flow_without_network(): void
    {
        Http::fake();
        $sandbox = $this->provider('sandbox');

        $paid = $sandbox->charge(10000, 'KES', $this->chargeOptions());
        $failed = $sandbox->charge(10000, 'KES', ['sandbox_outcome' => 'failed'] + $this->chargeOptions());

        $this->assertTrue($paid['metadata']['sandbox']);
        $this->assertArrayHasKey('checkout_form', $paid['metadata']);
        $this->assertSame('completed', $sandbox->getPaymentStatus((string) $paid['provider_payment_id']));
        $this->assertSame('failed', $sandbox->getPaymentStatus((string) $failed['provider_payment_id']));
        Http::assertNothingSent();
    }
}
