<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Moffhub\Billing\Providers\EquitelProvider;
use Moffhub\Billing\Tests\BaseTestCase;

class EquitelProviderTest extends BaseTestCase
{
    private function live(): EquitelProvider
    {
        return new EquitelProvider(
            apiKey: 'key',
            merchantCode: 'M1',
            consumerSecret: 'secret',
            accountNumber: '0011223344',
            merchantName: 'County',
            callbackUrl: 'https://example.com/billing/webhooks/equitel',
        );
    }

    private function sandbox(): EquitelProvider
    {
        return new EquitelProvider('', '', '', driver: 'sandbox');
    }

    public function test_name_and_configuration(): void
    {
        $this->assertSame('equitel', $this->live()->getName());
        $this->assertTrue($this->live()->isConfigured());
        $this->assertFalse((new EquitelProvider('', '', ''))->isConfigured());
        $this->assertTrue($this->sandbox()->isConfigured());
    }

    public function test_live_charge_pushes_to_the_wallet(): void
    {
        Cache::flush();
        Http::fake([
            '*/authentication/api/v3/authenticate/merchant' => Http::response(['accessToken' => 'tok']),
            '*/stkussdpush/initiate' => Http::response(['status' => true, 'transactionId' => 'EQ-1']),
        ]);

        $result = $this->live()->charge(150000, 'KES', ['reference' => 'INV-1', 'phone' => '0712345678']);

        $this->assertTrue($result['success']);
        $this->assertSame('EQ-1', $result['provider_payment_id']);
        $this->assertSame('pending', $result['status']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'stkussdpush')
            && $r['payment']['amount'] === '1500.00'
            && $r['payment']['mobileNumber'] === '254712345678'
            && $r['payment']['telco'] === 'Equitel');
    }

    public function test_live_charge_validates_input_and_refusals_fail(): void
    {
        $this->assertFalse($this->live()->charge(100, 'KES', ['reference' => 'bad ref!', 'phone' => '0712345678'])['success']);
        $this->assertFalse($this->live()->charge(100, 'KES', ['reference' => 'A1'])['success']);
        $this->assertFalse($this->live()->charge(100, 'USD', ['reference' => 'A1', 'phone' => '0712345678'])['success']);

        Cache::flush();
        Http::fake([
            '*/authenticate/merchant' => Http::response(['accessToken' => 'tok']),
            '*/stkussdpush/initiate' => Http::response(['status' => false, 'message' => 'Declined'], 400),
        ]);
        $this->assertSame('failed', $this->live()->charge(100, 'KES', ['reference' => 'A1', 'phone' => '0712345678'])['status']);
    }

    public function test_status_maps_the_answer(): void
    {
        Cache::flush();
        Http::fake([
            '*/authenticate/merchant' => Http::response(['accessToken' => 'tok']),
            '*/payments/DONE' => Http::response(['data' => ['status' => 'SUCCESS']]),
            '*/payments/BAD' => Http::response(['status' => 'failed']),
            '*/payments/WAIT' => Http::response(['status' => 'processing']),
        ]);

        $this->assertSame('completed', $this->live()->getPaymentStatus('DONE'));
        $this->assertSame('failed', $this->live()->getPaymentStatus('BAD'));
        $this->assertSame('pending', $this->live()->getPaymentStatus('WAIT'));
    }

    public function test_a_callback_is_never_verified_and_is_parsed_as_a_hint(): void
    {
        $request = Request::create('/webhook', 'POST', ['transactionId' => 'EQ-1', 'status' => 'success', 'amount' => '15.50', 'reference' => 'INV-1']);

        $this->assertFalse($this->live()->verifyWebhook($request));
        $event = $this->live()->parseWebhook($request);
        $this->assertSame('payment.completed', $event['event']);
        $this->assertSame('EQ-1', $event['provider_payment_id']);
        $this->assertSame(1550, $event['amount']);
        $this->assertTrue($event['metadata']['hint_only']);
    }

    public function test_refund_fails_closed(): void
    {
        $this->assertFalse($this->live()->refund('EQ-1')['success']);
    }

    public function test_sandbox_is_deterministic_and_never_touches_the_network(): void
    {
        Http::fake();
        $a = $this->sandbox()->charge(1000, 'KES', ['reference' => 'INV-9', 'phone' => '0712345678']);
        $b = $this->sandbox()->charge(1000, 'KES', ['reference' => 'INV-9', 'phone' => '0712345678']);
        $failed = $this->sandbox()->charge(1000, 'KES', ['reference' => 'INV-9', 'phone' => '0712345678', 'sandbox_outcome' => 'failed']);

        $this->assertSame($a['provider_payment_id'], $b['provider_payment_id']);
        $this->assertTrue($a['metadata']['sandbox']);
        $this->assertSame('completed', $this->sandbox()->getPaymentStatus((string) $a['provider_payment_id']));
        $this->assertSame('failed', $this->sandbox()->getPaymentStatus((string) $failed['provider_payment_id']));
        Http::assertNothingSent();
    }

    public function test_sandbox_refuses_to_run_in_production(): void
    {
        app()->detectEnvironment(fn (): string => 'production');

        $result = $this->sandbox()->charge(1000, 'KES', ['reference' => 'INV-9', 'phone' => '0712345678']);

        $this->assertFalse($result['success']);

        config(['billing.allow_sandbox_in_production' => true]);
        $this->assertTrue($this->sandbox()->charge(1000, 'KES', ['reference' => 'INV-9', 'phone' => '0712345678'])['success']);
    }
}
