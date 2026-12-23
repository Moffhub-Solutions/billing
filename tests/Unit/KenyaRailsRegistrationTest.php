<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Moffhub\Billing\Contracts\PaymentProviderInterface;
use Moffhub\Billing\PaymentManager;
use Moffhub\Billing\Providers\CbkGatewayProvider;
use Moffhub\Billing\Providers\EquitelProvider;
use Moffhub\Billing\Providers\PesaflowProvider;
use Moffhub\Billing\Providers\UnionPayProvider;
use Moffhub\Billing\Tests\BaseTestCase;

class KenyaRailsRegistrationTest extends BaseTestCase
{
    public function test_the_manager_resolves_the_new_drivers(): void
    {
        $manager = app(PaymentManager::class);

        $this->assertInstanceOf(EquitelProvider::class, $manager->driver('equitel'));
        $this->assertInstanceOf(PesaflowProvider::class, $manager->driver('pesaflow'));
        $this->assertInstanceOf(UnionPayProvider::class, $manager->driver('unionpay'));
        $this->assertInstanceOf(CbkGatewayProvider::class, $manager->driver('cbk'));
        $this->assertInstanceOf(PaymentProviderInterface::class, $manager->driver('cbk'));
    }

    public function test_they_are_not_offered_until_credentials_or_an_explicit_sandbox(): void
    {
        $manager = app(PaymentManager::class);

        foreach (['equitel', 'pesaflow', 'unionpay', 'cbk'] as $provider) {
            $this->assertFalse($manager->isProviderConfigured($provider), $provider);
        }

        config(['billing.providers.unionpay.driver' => 'sandbox', 'billing.providers.cbk.driver' => 'sandbox']);
        $this->assertTrue($manager->isProviderConfigured('unionpay'));
        $this->assertTrue($manager->isProviderConfigured('cbk'));

        config(['billing.providers.pesaflow' => [
            'api_client_id' => 'c', 'secret' => 's', 'key' => 'k', 'service_id' => '1', 'consumer_key' => 'ck', 'consumer_secret' => 'cs',
        ]]);
        $this->assertTrue($manager->isProviderConfigured('pesaflow'));
    }

    public function test_labels_methods_and_webhook_routes(): void
    {
        $manager = app(PaymentManager::class);

        $this->assertSame('eCitizen (Pesaflow)', $manager->providerLabel('pesaflow'));
        $this->assertSame('mobile_money', $manager->providerMethod('equitel')->value);
        $this->assertSame('card', $manager->providerMethod('unionpay')->value);
        $this->assertContains('pesaflow', $manager->getAvailableProviders());
        $this->assertTrue(app('router')->has('billing.webhooks.equitel'));
        $this->assertTrue(app('router')->has('billing.webhooks.pesaflow'));
        $this->assertTrue(app('router')->has('billing.webhooks.unionpay'));
    }
}
