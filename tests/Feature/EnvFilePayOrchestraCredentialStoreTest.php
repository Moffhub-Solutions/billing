<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Feature;

use Moffhub\Billing\Exceptions\PayOrchestraConnectException;
use Moffhub\Billing\PaymentManager;
use Moffhub\Billing\Services\EnvFilePayOrchestraCredentialStore;
use Moffhub\Billing\Support\PayOrchestra\PayOrchestraCredentials;
use Moffhub\Billing\Tests\BaseTestCase;

class EnvFilePayOrchestraCredentialStoreTest extends BaseTestCase
{
    private string $dir;

    private string $file;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/po-env-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->file = $this->dir.'/.env';
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{.,}*', GLOB_BRACE) ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        rmdir($this->dir);

        parent::tearDown();
    }

    private function credentials(string $secret = 'whsec_plain'): PayOrchestraCredentials
    {
        return new PayOrchestraCredentials('po_key_1', $secret, 'org_9', 'https://pay.moffhubsolutions.com');
    }

    public function test_it_replaces_its_keys_and_keeps_every_other_line_and_the_mode(): void
    {
        file_put_contents($this->file, "# top comment\nAPP_NAME=\"My App\"\nPAYORCHESTRA_API_KEY=old\n\n# keep me\nPAYORCHESTRA_API_KEY=duplicate\nDB_HOST=localhost");
        chmod($this->file, 0640);

        (new EnvFilePayOrchestraCredentialStore($this->file))->save($this->credentials());

        $contents = (string) file_get_contents($this->file);
        $this->assertStringContainsString("# top comment\nAPP_NAME=\"My App\"\nPAYORCHESTRA_API_KEY=po_key_1\n\n# keep me\n", $contents);
        $this->assertSame(1, substr_count($contents, 'PAYORCHESTRA_API_KEY='));
        $this->assertStringContainsString("DB_HOST=localhost\n", $contents);
        $this->assertStringContainsString('PAYORCHESTRA_URL=https://pay.moffhubsolutions.com', $contents);
        $this->assertStringContainsString('PAYORCHESTRA_WEBHOOK_SECRET=whsec_plain', $contents);
        $this->assertStringContainsString('PAYORCHESTRA_ORG_ID=org_9', $contents);
        $this->assertSame('0640', substr(sprintf('%o', fileperms($this->file)), -4));
        $this->assertSame([], glob($this->dir.'/.env.tmp*') ?: []);
    }

    public function test_it_quotes_values_with_spaces_hashes_quotes_and_dollars(): void
    {
        file_put_contents($this->file, "A=1\n");

        (new EnvFilePayOrchestraCredentialStore($this->file))->save($this->credentials('a b#c"d$e\\f'));

        $this->assertStringContainsString('PAYORCHESTRA_WEBHOOK_SECRET="a b#c\\"d\\$e\\\\f"', (string) file_get_contents($this->file));
    }

    public function test_it_refuses_control_characters(): void
    {
        file_put_contents($this->file, "A=1\n");

        $this->expectException(PayOrchestraConnectException::class);

        (new EnvFilePayOrchestraCredentialStore($this->file))->save($this->credentials("bad\nvalue"));
    }

    public function test_it_applies_to_config_and_forgets_cached_drivers(): void
    {
        file_put_contents($this->file, "A=1\n");
        $manager = $this->app()->make(PaymentManager::class);
        $manager->driver('payorchestra');

        $store = new EnvFilePayOrchestraCredentialStore($this->file);
        $store->save($this->credentials());

        $this->assertSame('po_key_1', config('billing.providers.payorchestra.api_key'));
        $this->assertSame('org_9', config('billing.providers.payorchestra.org_id'));
        $this->assertSame('po_key_1', $store->current()?->apiKey);
    }

    public function test_forget_removes_the_keys_and_clears_config(): void
    {
        file_put_contents($this->file, "A=1\nPAYORCHESTRA_API_KEY=x\nPAYORCHESTRA_URL=y\n");
        $store = new EnvFilePayOrchestraCredentialStore($this->file);
        $store->save($this->credentials());

        $store->forget();

        $this->assertSame("A=1\n", (string) file_get_contents($this->file));
        $this->assertNull($store->current());
    }

    public function test_it_refuses_a_missing_env_file_with_a_clear_message(): void
    {
        $this->expectException(PayOrchestraConnectException::class);
        $this->expectExceptionMessage('not writable');

        (new EnvFilePayOrchestraCredentialStore($this->dir.'/nope'))->save($this->credentials());
    }

    public function test_it_refuses_a_read_only_env_file(): void
    {
        file_put_contents($this->file, "A=1\n");
        chmod($this->file, 0444);

        if (is_writable($this->file)) {
            $this->markTestSkipped('Running as a user that ignores file modes.');
        }

        $this->expectException(PayOrchestraConnectException::class);

        (new EnvFilePayOrchestraCredentialStore($this->file))->save($this->credentials());
    }
}
