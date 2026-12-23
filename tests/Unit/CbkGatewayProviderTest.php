<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Moffhub\Billing\Providers\CbkGatewayProvider;
use Moffhub\Billing\Tests\BaseTestCase;

class CbkGatewayProviderTest extends BaseTestCase
{
    public function test_live_fails_closed_everywhere(): void
    {
        Http::fake();
        $live = new CbkGatewayProvider('live');

        $charge = $live->charge(1000, 'KES', ['reference' => 'A1']);

        $this->assertFalse($charge['success']);
        $this->assertSame(CbkGatewayProvider::UNAVAILABLE, $charge['metadata']['error']);
        $this->assertFalse($live->refund('x')['success']);
        $this->assertSame('unknown', $live->getPaymentStatus('SBX-CBK-0123456789AB-C'));
        $this->assertFalse($live->isConfigured());
        $this->assertFalse($live->verifyWebhook(Request::create('/w', 'POST')));
        Http::assertNothingSent();
    }

    public function test_sandbox_is_deterministic(): void
    {
        $sandbox = new CbkGatewayProvider('sandbox');

        $a = $sandbox->charge(1000, 'KES', ['reference' => 'A1']);
        $b = $sandbox->charge(1000, 'KES', ['reference' => 'A1']);

        $this->assertTrue($a['success']);
        $this->assertSame($a['provider_payment_id'], $b['provider_payment_id']);
        $this->assertTrue($a['metadata']['sandbox']);
        $this->assertSame('completed', $sandbox->getPaymentStatus((string) $a['provider_payment_id']));
        $this->assertTrue($sandbox->isConfigured());
        $this->assertFalse($sandbox->charge(0, 'KES', ['reference' => 'A1'])['success']);
        $this->assertFalse($sandbox->charge(100, 'USD', ['reference' => 'A1'])['success']);
        $this->assertSame('cbk', $sandbox->getName());
    }

    public function test_sandbox_is_refused_in_production(): void
    {
        app()->detectEnvironment(fn (): string => 'production');

        $this->assertFalse((new CbkGatewayProvider('sandbox'))->charge(1000, 'KES', ['reference' => 'A1'])['success']);
        $this->assertFalse((new CbkGatewayProvider('sandbox'))->isConfigured());
    }
}
