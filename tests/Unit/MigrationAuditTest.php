<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Support\Carbon;
use Illuminate\Support\ServiceProvider;
use Moffhub\Billing\BillingServiceProvider;
use Moffhub\Billing\Services\MigrationAudit;
use Moffhub\Billing\Tests\BaseTestCase;

class MigrationAuditTest extends BaseTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/billing-migrations-'.bin2hex(random_bytes(6));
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

    private function source(): string
    {
        return __DIR__.'/../../src/Database/Migrations';
    }

    /**
     * @return list<string>
     */
    private function order(): array
    {
        $order = (new \ReflectionClassConstant(BillingServiceProvider::class, 'MIGRATION_ORDER'))->getValue();
        $this->assertIsArray($order);

        return array_values(array_filter($order, is_string(...)));
    }

    public function test_names_ignore_the_timestamp(): void
    {
        $this->assertSame('create_billing_wallets_table.php', MigrationAudit::nameOf('/x/2026_12_24_000001_create_billing_wallets_table.php'));
        $this->assertSame('create_billing_wallets_table.php', MigrationAudit::nameOf('2031_01_02_030405_create_billing_wallets_table.php'));
        $this->assertSame('wallets', MigrationAudit::keyOf('2026_12_24_000001_create_billing_wallets_table.php'));
        $this->assertSame('add_geo_columns_to_payments', MigrationAudit::keyOf('2026_12_03_000001_add_geo_columns_to_payments_table.php'));
    }

    public function test_every_package_migration_is_unpublished_in_an_empty_app(): void
    {
        $audit = new MigrationAudit($this->source(), $this->directory);

        $this->assertCount(count(glob($this->source().'/*.php') ?: []), $audit->unpublished());
        $this->assertContains('add_geo_columns_to_payments_table.php', $audit->unpublished());
    }

    public function test_published_copies_are_found_whatever_their_timestamp(): void
    {
        touch($this->directory.'/2030_05_05_050505_create_billing_wallets_table.php');
        touch($this->directory.'/2030_05_05_050506_create_billing_plans_table.php');

        $unpublished = (new MigrationAudit($this->source(), $this->directory))->unpublished();

        $this->assertNotContains('create_billing_wallets_table.php', $unpublished);
        $this->assertNotContains('create_billing_plans_table.php', $unpublished);
        $this->assertContains('create_billing_features_table.php', $unpublished);
    }

    public function test_a_fully_published_app_has_nothing_left(): void
    {
        foreach (glob($this->source().'/*.php') ?: [] as $file) {
            touch($this->directory.'/2030_01_01_000000_'.MigrationAudit::nameOf($file));
        }

        $this->assertSame([], (new MigrationAudit($this->source(), $this->directory))->unpublished());
        $this->assertSame([], (new MigrationAudit($this->source(), $this->directory))->publishPlan($this->directory, $this->order()));
    }

    public function test_the_plan_only_publishes_what_is_missing_and_keeps_dependency_order(): void
    {
        touch($this->directory.'/2030_01_01_000000_create_billing_plans_table.php');
        touch($this->directory.'/2030_01_01_000001_create_billing_features_table.php');

        $paths = (new MigrationAudit($this->source(), $this->directory))
            ->publishPlan($this->directory, $this->order(), Carbon::parse('2031-02-03 04:05:06'));

        $destinations = array_values($paths);
        $names = array_map(fn (string $path): string => MigrationAudit::nameOf($path), $destinations);

        $this->assertNotContains('create_billing_plans_table.php', $names);
        $this->assertNotContains('create_billing_features_table.php', $names);

        // Timestamps are unique and ascending, so the migrator keeps the planned order.
        $stamps = array_map(fn (string $path): string => substr(basename($path), 0, 17), $destinations);
        $this->assertSame($stamps, array_values(array_unique($stamps)));
        $sorted = $stamps;
        sort($sorted);
        $this->assertSame($sorted, $stamps);
        $this->assertSame('2031_02_03_040506', $stamps[0]);

        $position = fn (string $name): int => (int) array_search($name, $names, true);

        $this->assertLessThan($position('create_billing_payments_table.php'), $position('create_billing_invoices_table.php'));
        $this->assertLessThan($position('add_payment_group_to_payments_table.php'), $position('create_billing_payments_table.php'));
        $this->assertLessThan($position('add_geo_columns_to_payments_table.php'), $position('create_billing_payments_table.php'));
        $this->assertLessThan($position('add_unique_provider_payment_id_to_payments_table.php'), $position('create_billing_payments_table.php'));
        $this->assertLessThan($position('create_billing_wallet_transactions_table.php'), $position('create_billing_wallets_table.php'));
        $this->assertLessThan($position('create_billing_coupon_redemptions_table.php'), $position('create_billing_coupons_table.php'));
    }

    public function test_a_migration_missing_from_the_order_is_still_published_after_the_listed_ones(): void
    {
        $paths = (new MigrationAudit($this->source(), $this->directory))
            ->publishPlan($this->directory, ['plans', 'features']);

        $names = array_map(fn (string $path): string => MigrationAudit::nameOf($path), array_values($paths));

        $this->assertSame('create_billing_plans_table.php', $names[0]);
        $this->assertSame('create_billing_features_table.php', $names[1]);
        $this->assertCount(count(glob($this->source().'/*.php') ?: []), $names);
    }

    public function test_every_package_migration_has_a_place_in_the_publish_order(): void
    {
        $keys = array_map(fn (string $file): string => MigrationAudit::keyOf($file), glob($this->source().'/*.php') ?: []);

        $this->assertSame([], array_values(array_diff($keys, $this->order())), 'Add the new migration to BillingServiceProvider::MIGRATION_ORDER.');
    }

    public function test_the_billing_health_command_warns_about_unpublished_migrations(): void
    {
        $this->app()->instance(MigrationAudit::class, new MigrationAudit($this->source(), $this->directory));

        $this->billingArtisan('billing:health')
            ->expectsOutputToContain('package migration(s) have not been published')
            ->expectsOutputToContain('create_billing_wallets_table.php')
            ->expectsOutputToContain('vendor:publish --tag=billing-migrations')
            ->assertExitCode(0);
    }

    public function test_the_billing_health_command_is_quiet_when_everything_is_published(): void
    {
        foreach (glob($this->source().'/*.php') ?: [] as $file) {
            touch($this->directory.'/2030_01_01_000000_'.MigrationAudit::nameOf($file));
        }

        $this->app()->instance(MigrationAudit::class, new MigrationAudit($this->source(), $this->directory));

        $this->billingArtisan('billing:health')
            ->doesntExpectOutputToContain('have not been published')
            ->assertExitCode(0);
    }

    public function test_the_provider_registers_only_the_missing_migrations_for_vendor_publish(): void
    {
        touch($this->directory.'/2030_01_01_000000_create_billing_plans_table.php');

        $provider = new class($this->app()) extends BillingServiceProvider
        {
            public function register(): void {}

            public function publishInto(string $from, string $to): void
            {
                $this->publishBillingMigrations($from, $to);
            }
        };
        $provider->publishInto($this->source(), $this->directory);

        $paths = ServiceProvider::pathsToPublish($provider::class, 'billing-migrations');
        $names = array_map(fn (string $path): string => MigrationAudit::nameOf($path), array_values($paths));

        $this->assertNotContains('create_billing_plans_table.php', $names);
        $this->assertContains('create_billing_features_table.php', $names);
        $this->assertContains('add_geo_columns_to_payments_table.php', $names);
        $this->assertCount(count(glob($this->source().'/*.php') ?: []) - 1, $names);
    }
}
