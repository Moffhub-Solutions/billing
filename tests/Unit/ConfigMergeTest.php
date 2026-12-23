<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Support\ServiceProvider;
use Moffhub\Billing\BillingServiceProvider;
use Moffhub\Billing\Support\ConfigMerger;
use Moffhub\Billing\Tests\BaseTestCase;

class ConfigMergeTest extends BaseTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/billing-config-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);

        parent::tearDown();
    }

    public function test_laravels_own_merge_is_shallow_for_nested_arrays(): void
    {
        $defaults = $this->directory.'/defaults.php';
        file_put_contents($defaults, "<?php return ['wallet' => ['allow_negative' => false, 'overdraft_limit' => 0]];");

        $this->app()->make('config')->set('probe', ['wallet' => ['allow_negative' => true]]);

        $provider = new class($this->app()) extends ServiceProvider
        {
            public function merge(string $path, string $key): void
            {
                $this->mergeConfigFrom($path, $key);
            }
        };
        $provider->merge($defaults, 'probe');

        // The app's nested block replaced the default one, so the newer key is gone.
        $this->assertSame(['allow_negative' => true], $this->app()->make('config')->get('probe.wallet'));
    }

    public function test_the_package_merge_adds_keys_missing_from_nested_blocks(): void
    {
        $merged = ConfigMerger::merge(
            ['wallet' => ['allow_negative' => false, 'overdraft_limit' => 0, 'deep' => ['a' => 1, 'b' => 2]], 'currency' => 'KES'],
            ['wallet' => ['allow_negative' => true, 'deep' => ['a' => 9]]],
        );

        $this->assertSame([
            'wallet' => ['allow_negative' => true, 'deep' => ['a' => 9, 'b' => 2], 'overdraft_limit' => 0],
            'currency' => 'KES',
        ], $merged);
    }

    public function test_app_values_always_win_including_falsy_ones_and_other_types(): void
    {
        $merged = ConfigMerger::merge(
            ['a' => true, 'b' => 5, 'c' => ['x' => 1], 'd' => 'text'],
            ['a' => false, 'b' => null, 'c' => 'scalar', 'd' => ['now' => 'array']],
        );

        $this->assertSame(['a' => false, 'b' => null, 'c' => 'scalar', 'd' => ['now' => 'array']], $merged);
    }

    public function test_a_list_in_the_app_replaces_the_default_list_wholesale(): void
    {
        // Wallet packs are keyed by slug, but they are the app's own catalogue: its set replaces the default one.
        $merged = ConfigMerger::merge(
            ['enabled_providers' => ['mpesa', 'paystack'], 'wallet' => ['packs' => ['starter' => ['credits' => 100], 'pro' => ['credits' => 1000]]]],
            ['enabled_providers' => ['airtel'], 'wallet' => ['packs' => ['custom' => ['credits' => 5]]]],
        );

        $this->assertSame(['airtel'], $merged['enabled_providers']);
        $wallet = $merged['wallet'];
        $this->assertIsArray($wallet);
        $this->assertSame(['custom' => ['credits' => 5]], $wallet['packs'] ?? null);
    }

    public function test_an_empty_app_list_is_kept_and_lists_are_never_merged_by_index(): void
    {
        $merged = ConfigMerger::merge(['enabled_providers' => ['mpesa', 'paystack']], ['enabled_providers' => []]);
        $this->assertSame([], $merged['enabled_providers']);

        $merged = ConfigMerger::merge(['thresholds' => [80, 90, 100]], ['thresholds' => [50]]);
        $this->assertSame([50], $merged['thresholds']);
    }

    public function test_missing_lists_dot_paths_and_does_not_descend_into_lists(): void
    {
        $missing = ConfigMerger::missing(
            ['a' => 1, 'wallet' => ['allow_negative' => false, 'packs' => ['x' => ['credits' => 1]], 'deep' => ['k' => 1]], 'list' => [1, 2]],
            ['wallet' => ['allow_negative' => true, 'packs' => []], 'list' => [9]],
        );

        $this->assertSame(['a', 'wallet.deep'], $missing);
    }

    public function test_the_provider_fills_nested_keys_an_older_published_config_lacks(): void
    {
        $config = $this->app()->make('config');
        $config->set('billing.wallet', ['allow_negative' => true]);
        $config->set('billing.geo', null);

        (new BillingServiceProvider($this->app()))->register();

        $this->assertTrue($config->get('billing.wallet.allow_negative'));
        $this->assertTrue($config->has('billing.wallet.overdraft_limit'));
        $this->assertIsArray($config->get('billing.wallet.packs'));
        $this->assertNull($config->get('billing.geo'));
    }

    public function test_config_diff_lists_missing_keys_and_exits_zero_by_default(): void
    {
        $path = $this->directory.'/billing.php';
        file_put_contents($path, "<?php return ['currency' => 'KES', 'wallet' => ['allow_negative' => true]];");

        $this->billingArtisan('billing:config-diff', ['--path' => $path])
            ->expectsOutputToContain('not in yours')
            ->expectsOutputToContain('wallet.overdraft_limit')
            ->expectsOutputToContain('geo')
            ->assertExitCode(0);
    }

    public function test_config_diff_fails_only_when_asked(): void
    {
        $path = $this->directory.'/billing.php';
        file_put_contents($path, "<?php return ['currency' => 'KES'];");

        $this->billingArtisan('billing:config-diff', ['--path' => $path, '--fail' => true])->assertExitCode(1);
    }

    public function test_config_diff_is_clean_for_a_full_copy(): void
    {
        $path = $this->directory.'/billing.php';
        copy(__DIR__.'/../../src/Config/billing.php', $path);

        $this->billingArtisan('billing:config-diff', ['--path' => $path, '--fail' => true])
            ->expectsOutputToContain('every key')
            ->assertExitCode(0);
    }

    public function test_config_diff_without_a_published_file_is_not_an_error(): void
    {
        $this->billingArtisan('billing:config-diff', ['--path' => $this->directory.'/nope.php', '--fail' => true])
            ->expectsOutputToContain('package defaults apply')
            ->assertExitCode(0);
    }
}
