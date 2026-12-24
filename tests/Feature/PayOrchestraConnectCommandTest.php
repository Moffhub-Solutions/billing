<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Feature;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Moffhub\Billing\Contracts\PayOrchestraCredentialStore;
use Moffhub\Billing\Support\PayOrchestra\PayOrchestraCredentials;
use Moffhub\Billing\Tests\BaseTestCase;
use Moffhub\Billing\Tests\Fixtures\PayOrchestra\MemoryCredentialStore;
use Symfony\Component\Console\Output\BufferedOutput;

class PayOrchestraConnectCommandTest extends BaseTestCase
{
    private const string CODE = 'pcn_SECRETCODE123';

    private const string KEY = 'po_live_SECRETKEY456';

    private const string SECRET = 'whsec_SECRETWEBHOOK789';

    private MemoryCredentialStore $store;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new MemoryCredentialStore;
        $this->app()->instance(PayOrchestraCredentialStore::class, $this->store);

        config([
            'app.url' => 'https://app.example.test',
            'billing.payorchestra.connect_hosts' => ['pay.moffhubsolutions.com'],
            'billing.payorchestra.block_private_addresses' => false,
        ]);
    }

    private function fakeBackbone(bool $delivered = true, bool $enabled = true): void
    {
        Http::fake([
            '*/api/v1/connect/exchange' => Http::response(['data' => [
                'api_key' => self::KEY,
                'webhook_secret' => self::SECRET,
                'org_id' => 'org_1',
                'base_url' => 'https://pay.moffhubsolutions.com',
                'service' => ['slug' => 'voter-register', 'name' => 'Voter Register', 'reference_prefix' => 'VR'],
                'enabled' => $enabled,
            ]]),
            '*/api/v1/client/connect/confirm' => Http::response(['data' => [
                'delivered' => $delivered,
                'http_status' => $delivered ? 200 : 202,
                'message' => $delivered ? 'Delivered.' : 'Callback answered 202.',
            ]]),
        ]);
    }

    public function test_link_option_connects_and_prints_a_summary_without_secrets(): void
    {
        $this->fakeBackbone();
        $link = 'https://app.example.test/admin/settings/payments?connect='.self::CODE.'&backbone='.urlencode('https://pay.moffhubsolutions.com');

        $this->billingArtisan('billing:payorchestra-connect', ['--link' => $link])
            ->expectsOutputToContain('Voter Register')
            ->expectsOutputToContain('Reference prefix: VR')
            ->expectsOutputToContain('Connected to PayOrchestra')
            ->doesntExpectOutputToContain(self::KEY)
            ->doesntExpectOutputToContain(self::SECRET)
            ->doesntExpectOutputToContain(self::CODE)
            ->assertExitCode(0);

        $this->assertSame(self::KEY, $this->store->stored?->apiKey);
    }

    public function test_code_argument_with_backbone_option(): void
    {
        $this->fakeBackbone();

        $this->billingArtisan('billing:payorchestra-connect', ['code' => self::CODE, '--backbone' => 'https://pay.moffhubsolutions.com'])
            ->assertExitCode(0);

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/connect/exchange') && $request['code'] === self::CODE);
    }

    public function test_hidden_input_path_when_no_code_is_given(): void
    {
        $this->fakeBackbone();

        $this->billingArtisan('billing:payorchestra-connect')
            ->expectsQuestion('Connect code', self::CODE)
            ->doesntExpectOutputToContain(self::CODE)
            ->assertExitCode(0);

        $this->assertSame(1, $this->store->saves);
    }

    public function test_undelivered_callback_exits_1_and_says_so(): void
    {
        $this->fakeBackbone(delivered: false);

        $this->billingArtisan('billing:payorchestra-connect', ['code' => self::CODE])
            ->expectsOutputToContain('NOT delivered')
            ->assertExitCode(1);

        $this->assertSame(1, $this->store->saves);
    }

    public function test_switched_off_product_prints_the_reminder(): void
    {
        $this->fakeBackbone(enabled: false);

        $this->billingArtisan('billing:payorchestra-connect', ['code' => self::CODE])
            ->expectsOutputToContain('switched off in the PayOrchestra console')
            ->assertExitCode(0);
    }

    public function test_refused_code_exits_1_without_echoing_the_code(): void
    {
        Http::fake(['*' => Http::response(['message' => 'no'], 422)]);

        $this->billingArtisan('billing:payorchestra-connect', ['code' => self::CODE])
            ->expectsOutputToContain('invalid, expired or already used')
            ->doesntExpectOutputToContain(self::CODE)
            ->assertExitCode(1);
    }

    public function test_offlist_backbone_exits_1(): void
    {
        Http::fake();

        $this->billingArtisan('billing:payorchestra-connect', ['code' => self::CODE, '--backbone' => 'https://evil.example.com'])
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_ping_reruns_confirm(): void
    {
        $this->store->stored = new PayOrchestraCredentials(self::KEY, self::SECRET, 'org_1', 'https://pay.moffhubsolutions.com');
        $this->fakeBackbone();

        $this->billingArtisan('billing:payorchestra-connect', ['--ping' => true])
            ->doesntExpectOutputToContain(self::KEY)
            ->assertExitCode(0);
    }

    public function test_ping_without_credentials_exits_1(): void
    {
        $this->billingArtisan('billing:payorchestra-connect', ['--ping' => true])
            ->expectsOutputToContain('not connected')
            ->assertExitCode(1);
    }

    public function test_disconnect_with_force_and_with_confirmation(): void
    {
        $this->store->stored = new PayOrchestraCredentials(self::KEY, self::SECRET, 'org_1', 'https://pay.moffhubsolutions.com');

        $this->billingArtisan('billing:payorchestra-connect', ['--disconnect' => true])
            ->expectsConfirmation('Remove the PayOrchestra credentials from this app?', 'no')
            ->assertExitCode(0);
        $this->assertNotNull($this->store->stored);

        $this->billingArtisan('billing:payorchestra-connect', ['--disconnect' => true, '--force' => true])
            ->assertExitCode(0);
        $this->assertNull($this->store->stored);
    }

    public function test_the_buffered_output_never_holds_secrets(): void
    {
        $this->fakeBackbone();
        $output = new BufferedOutput;

        $this->app()->make(Kernel::class)->call('billing:payorchestra-connect', ['code' => self::CODE], $output);

        $text = $output->fetch();
        $this->assertStringNotContainsString(self::KEY, $text);
        $this->assertStringNotContainsString(self::SECRET, $text);
        $this->assertStringNotContainsString(self::CODE, $text);
    }
}
