<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Moffhub\Billing\Providers\UnionPayProvider;
use Moffhub\Billing\Tests\BaseTestCase;

class UnionPayProviderTest extends BaseTestCase
{
    private function provider(string $driver = 'live'): UnionPayProvider
    {
        return new UnionPayProvider('https://acquirer.example/api', 'MID1', 'whsec', 'kcb', $driver, 'https://example.com/billing/webhooks/unionpay');
    }

    /** @return array<string, mixed> */
    private function chargeOptions(): array
    {
        return ['reference' => 'BILL-7', 'return_url' => 'https://county.example/return', 'name' => 'Jane'];
    }

    public function test_charge_creates_a_signed_order_and_returns_the_checkout_url(): void
    {
        Http::fake(['https://acquirer.example/api/v1/orders' => Http::response(['order_id' => 'ORD1', 'checkout_url' => 'https://acquirer.example/pay/ORD1'])]);

        $result = $this->provider()->charge(500000, 'KES', $this->chargeOptions());

        $this->assertTrue($result['success']);
        $this->assertSame('ORD1', $result['provider_payment_id']);
        $this->assertSame('https://acquirer.example/pay/ORD1', $result['metadata']['checkout_url']);
        Http::assertSent(function ($request): bool {
            $expected = hash_hmac('sha256', (string) json_encode($request->data()), 'whsec');

            return $request['card_scheme'] === 'unionpay'
                && $request['amount'] === 500000
                && $request->header('X-Signature') === [$expected]
                && $request->header('X-Merchant-Id') === ['MID1'];
        });
    }

    public function test_charge_validation_and_acquirer_failure(): void
    {
        $this->assertFalse($this->provider()->charge(100, 'KES', ['reference' => 'bad ref'])['success']);
        $this->assertFalse($this->provider()->charge(0, 'KES', $this->chargeOptions())['success']);
        $this->assertFalse($this->provider()->charge(100, 'KES', ['reference' => 'A1'])['success']);

        Http::fake(['*/v1/orders' => Http::response(['error' => 'no'], 400)]);
        $this->assertFalse($this->provider()->charge(100, 'KES', $this->chargeOptions())['success']);
    }

    public function test_status_query(): void
    {
        Http::fake([
            '*/v1/orders/PAID' => Http::response(['data' => ['status' => 'captured']]),
            '*/v1/orders/BAD' => Http::response(['status' => 'declined']),
            '*/v1/orders/NEW' => Http::response(['status' => 'created']),
        ]);

        $this->assertSame('completed', $this->provider()->getPaymentStatus('PAID'));
        $this->assertSame('failed', $this->provider()->getPaymentStatus('BAD'));
        $this->assertSame('pending', $this->provider()->getPaymentStatus('NEW'));
        $this->assertSame('unknown', $this->provider()->getPaymentStatus('../x'));
    }

    public function test_the_notification_signature_is_verified_over_the_exact_body(): void
    {
        $body = (string) json_encode(['order_id' => 'ORD1', 'order_ref' => 'BILL-7', 'status' => 'paid', 'amount' => 500000, 'currency' => 'KES']);
        $good = hash_hmac('sha256', $body, 'whsec');

        $ok = Request::create('/w', 'POST', [], [], [], ['HTTP_X_SIGNATURE' => strtoupper($good), 'CONTENT_TYPE' => 'application/json'], $body);
        $forged = Request::create('/w', 'POST', [], [], [], ['HTTP_X_SIGNATURE' => 'deadbeef', 'CONTENT_TYPE' => 'application/json'], $body);
        $unsigned = Request::create('/w', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);

        $this->assertTrue($this->provider()->verifyWebhook($ok));
        $this->assertFalse($this->provider()->verifyWebhook($forged));
        $this->assertFalse($this->provider()->verifyWebhook($unsigned));
        $this->assertFalse((new UnionPayProvider('https://a.example', 'M', ''))->verifyWebhook($ok));

        $event = $this->provider()->parseWebhook($ok);
        $this->assertSame('payment.completed', $event['event']);
        $this->assertSame('ORD1', $event['provider_payment_id']);
        $this->assertSame(500000, $event['amount']);
    }

    public function test_refund_fails_closed_and_configuration(): void
    {
        $this->assertFalse($this->provider()->refund('ORD1')['success']);
        $this->assertTrue($this->provider()->isConfigured());
        $this->assertFalse((new UnionPayProvider('http://insecure.example', 'M', 's'))->isConfigured());
        $this->assertSame('unionpay', $this->provider()->getName());
    }

    public function test_sandbox_needs_no_network(): void
    {
        Http::fake();
        $sandbox = $this->provider('sandbox');

        $paid = $sandbox->charge(1000, 'KES', $this->chargeOptions());
        $pending = $sandbox->charge(1000, 'KES', ['sandbox_outcome' => 'pending'] + $this->chargeOptions());

        $this->assertStringContainsString('sandbox.invalid', (is_string($paid['metadata']['checkout_url']) ? $paid['metadata']['checkout_url'] : ''));
        $this->assertSame('completed', $sandbox->getPaymentStatus((string) $paid['provider_payment_id']));
        $this->assertSame('pending', $sandbox->getPaymentStatus((string) $pending['provider_payment_id']));
        Http::assertNothingSent();
    }
}
