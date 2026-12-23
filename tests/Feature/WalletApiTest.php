<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Feature;

use Moffhub\Billing\Services\WalletService;
use Moffhub\Billing\Tests\BaseTestCase;
use Moffhub\Billing\Tests\Fixtures\Models\Company;
use Moffhub\Billing\Tests\Fixtures\Models\User;

class WalletApiTest extends BaseTestCase
{
    protected Company $company;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setConfig('billing.wallet.packs', [
            'small' => ['name' => 'Small', 'credits' => 100, 'price' => 50000, 'currency' => 'KES'],
        ]);

        $this->company = Company::create(['name' => 'Wallet API Co']);
        $this->user = User::create(['name' => 'Wallet User', 'email' => 'wallet@example.com', 'company_id' => $this->company->id]);
    }

    public function test_the_balance_is_zero_before_any_wallet_exists(): void
    {
        $this->actingAs($this->user)->getJson('/api/billing/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.low_balance_threshold', null);
    }

    public function test_the_balance_and_threshold_are_shown(): void
    {
        $wallets = $this->app()->make(WalletService::class);
        $wallets->credit($this->company, 40);
        $wallets->setLowBalanceThreshold($this->company, 10);

        $this->actingAs($this->user)->getJson('/api/billing/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance', 40)
            ->assertJsonPath('data.low_balance_threshold', 10);
    }

    public function test_the_ledger_is_listed_newest_first_paginated_and_filterable(): void
    {
        $wallets = $this->app()->make(WalletService::class);
        $wallets->credit($this->company, 50, description: 'First');
        $wallets->debit($this->company, 5, description: 'Second');
        $wallets->debit($this->company, 5, description: 'Third');

        $this->actingAs($this->user)->getJson('/api/billing/wallet/transactions?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.description', 'Third')
            ->assertJsonPath('data.0.type', 'debit')
            ->assertJsonPath('data.0.amount', -5)
            ->assertJsonPath('data.0.balance_after', 40)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);

        $this->actingAs($this->user)->getJson('/api/billing/wallet/transactions?type=credit')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->user)->getJson('/api/billing/wallet/transactions?type=bogus')->assertUnprocessable();
    }

    public function test_one_billable_never_sees_anothers_ledger(): void
    {
        $other = Company::create(['name' => 'Other']);
        $this->app()->make(WalletService::class)->credit($other, 99);

        $this->actingAs($this->user)->getJson('/api/billing/wallet/transactions')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->actingAs($this->user)->getJson('/api/billing/wallet')->assertJsonPath('data.balance', 0);
    }

    public function test_the_packs_are_listed(): void
    {
        $this->actingAs($this->user)->getJson('/api/billing/wallet/packs')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'small')
            ->assertJsonPath('data.0.credits', 100)
            ->assertJsonPath('data.0.price', 50000);
    }

    public function test_a_top_up_by_pack_returns_the_pending_payment(): void
    {
        $this->actingAs($this->user)->postJson('/api/billing/wallet/top-up', ['pack' => 'small', 'provider' => 'manual'])
            ->assertCreated()
            ->assertJsonPath('data.amount', 50000)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.metadata.type', 'wallet_topup');
    }

    public function test_an_unknown_pack_is_a_422(): void
    {
        $this->actingAs($this->user)->postJson('/api/billing/wallet/top-up', ['pack' => 'nope'])
            ->assertUnprocessable();
    }

    public function test_a_pack_is_required_unless_custom_top_ups_are_on(): void
    {
        $this->actingAs($this->user)->postJson('/api/billing/wallet/top-up', [])->assertUnprocessable();
        $this->actingAs($this->user)->postJson('/api/billing/wallet/top-up', ['credits' => 10, 'price' => 100])->assertUnprocessable();
    }

    public function test_custom_credits_and_price_are_accepted_when_enabled(): void
    {
        $this->setConfig('billing.wallet.allow_custom_topup', true);

        $this->actingAs($this->user)->postJson('/api/billing/wallet/top-up', ['credits' => 10, 'price' => 1000, 'provider' => 'manual'])
            ->assertCreated()
            ->assertJsonPath('data.amount', 1000)
            ->assertJsonPath('data.metadata.credits', 10);
    }

    public function test_a_caller_with_no_billable_gets_a_404(): void
    {
        $orphan = User::create(['name' => 'No Company', 'email' => 'orphan@example.com']);

        $this->actingAs($orphan)->getJson('/api/billing/wallet')->assertNotFound();
        $this->actingAs($orphan)->postJson('/api/billing/wallet/top-up', ['pack' => 'small'])->assertNotFound();
    }
}
