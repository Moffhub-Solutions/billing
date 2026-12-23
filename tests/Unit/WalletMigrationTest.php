<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Support\Facades\Schema;
use Moffhub\Billing\BillingServiceProvider;
use Moffhub\Billing\Tests\BaseTestCase;

class WalletMigrationTest extends BaseTestCase
{
    public function test_the_wallet_tables_exist_and_their_down_migrations_work_on_sqlite(): void
    {
        $this->assertTrue(Schema::hasTable('billing_wallets'));
        $this->assertTrue(Schema::hasTable('billing_wallet_transactions'));

        foreach (['2026_12_24_000002_create_billing_wallet_transactions_table.php', '2026_12_24_000001_create_billing_wallets_table.php'] as $file) {
            $migration = require __DIR__.'/../../src/Database/Migrations/'.$file;
            $migration->down();
        }

        $this->assertFalse(Schema::hasTable('billing_wallet_transactions'));
        $this->assertFalse(Schema::hasTable('billing_wallets'));
    }

    public function test_the_published_order_puts_wallets_after_payments_and_before_their_transactions(): void
    {
        $order = (new \ReflectionClassConstant(BillingServiceProvider::class, 'MIGRATION_ORDER'))->getValue();

        $this->assertIsArray($order);
        $this->assertGreaterThan(array_search('payments', $order, true), array_search('wallets', $order, true));
        $this->assertGreaterThan(array_search('wallets', $order, true), array_search('wallet_transactions', $order, true));
    }
}
