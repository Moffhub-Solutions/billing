<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Moffhub\Billing\Enums\WalletSource;
use Moffhub\Billing\Enums\WalletTransactionType;
use Moffhub\Billing\Events\WalletCredited;
use Moffhub\Billing\Events\WalletDebited;
use Moffhub\Billing\Events\WalletDepleted;
use Moffhub\Billing\Events\WalletLowBalance;
use Moffhub\Billing\Exceptions\ImmutableWalletTransactionException;
use Moffhub\Billing\Exceptions\InsufficientCreditsException;
use Moffhub\Billing\Models\Wallet;
use Moffhub\Billing\Models\WalletTransaction;
use Moffhub\Billing\Services\WalletService;
use Moffhub\Billing\Tests\BaseTestCase;
use Moffhub\Billing\Tests\Fixtures\Models\Company;

class WalletServiceTest extends BaseTestCase
{
    protected Company $company;

    protected WalletService $wallets;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Wallet Co']);
        $this->wallets = $this->app()->make(WalletService::class);
    }

    public function test_a_billable_with_no_wallet_has_a_zero_balance_and_nothing_is_created_by_reading(): void
    {
        $this->assertSame(0, $this->wallets->balance($this->company));
        $this->assertSame(0, $this->company->walletBalance());
        $this->assertSame(0, Wallet::query()->count());
    }

    public function test_the_wallet_is_created_on_first_credit_and_credits_accumulate(): void
    {
        $first = $this->wallets->credit($this->company, 100, WalletSource::TopUp, description: 'Starter pack');
        $second = $this->wallets->credit($this->company, 50);

        $this->assertSame(150, $this->wallets->balance($this->company));
        $this->assertSame(1, Wallet::query()->count());
        $this->assertSame(WalletTransactionType::Credit, $first->type);
        $this->assertSame(100, $first->balance_after);
        $this->assertSame(150, $second->balance_after);
        $this->assertSame('topup', $first->source);
        $this->assertSame('admin', $second->source);
    }

    public function test_a_credit_is_whatever_integer_the_app_says(): void
    {
        $this->wallets->credit($this->company, 10);

        $this->wallets->debit($this->company, 1, 'sms-1', 'One segment');
        $this->wallets->debit($this->company, 3, 'sms-2', 'Three segments');

        $this->assertSame(6, $this->wallets->balance($this->company));
        $this->assertSame(-3, WalletTransaction::query()->where('idempotency_key', 'sms-2')->sole()->amount);
    }

    public function test_a_debit_beyond_the_balance_is_refused_and_leaves_the_wallet_alone(): void
    {
        $this->wallets->credit($this->company, 5);

        try {
            $this->wallets->debit($this->company, 6);
            $this->fail('Expected InsufficientCreditsException.');
        } catch (InsufficientCreditsException $e) {
            $this->assertSame(6, $e->required);
            $this->assertSame(5, $e->available);
            $this->assertSame(402, $e->getStatusCode());
        }

        $this->assertSame(5, $this->wallets->balance($this->company));
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    public function test_an_exact_spend_down_to_zero_is_allowed(): void
    {
        $this->wallets->credit($this->company, 5);
        $this->wallets->debit($this->company, 5);

        $this->assertSame(0, $this->wallets->balance($this->company));
    }

    public function test_a_repeated_idempotency_key_returns_the_original_debit_without_spending_again(): void
    {
        $this->wallets->credit($this->company, 10);

        $first = $this->wallets->debit($this->company, 4, 'req-1');
        $again = $this->wallets->debit($this->company, 4, 'req-1');

        $this->assertTrue($first->is($again));
        $this->assertSame(6, $this->wallets->balance($this->company));
        $this->assertSame(2, WalletTransaction::query()->count());
    }

    public function test_a_repeated_idempotency_key_on_a_credit_credits_once(): void
    {
        $this->wallets->credit($this->company, 10, WalletSource::TopUp, 'payment:1');
        $this->wallets->credit($this->company, 10, WalletSource::TopUp, 'payment:1');

        $this->assertSame(10, $this->wallets->balance($this->company));
    }

    public function test_idempotency_keys_are_per_wallet(): void
    {
        $other = Company::create(['name' => 'Other Co']);

        $this->wallets->credit($this->company, 5, idempotencyKey: 'k');
        $this->wallets->credit($other, 7, idempotencyKey: 'k');

        $this->assertSame(5, $this->wallets->balance($this->company));
        $this->assertSame(7, $this->wallets->balance($other));
    }

    public function test_amounts_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->wallets->credit($this->company, 0);
    }

    public function test_a_debit_amount_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->wallets->debit($this->company, -3);
    }

    public function test_overdraft_per_call_lets_one_debit_go_negative_up_to_the_limit(): void
    {
        $this->wallets->credit($this->company, 2);

        $this->wallets->debit($this->company, 5, overdraft: 3);

        $this->assertSame(-3, $this->wallets->balance($this->company));

        $this->expectException(InsufficientCreditsException::class);
        $this->wallets->debit($this->company, 1, overdraft: 3);
    }

    public function test_config_can_allow_a_negative_balance_with_a_limit(): void
    {
        $this->setConfig('billing.wallet.allow_negative', true);
        $this->setConfig('billing.wallet.overdraft_limit', 10);

        $this->wallets->debit($this->company, 10);
        $this->assertSame(-10, $this->wallets->balance($this->company));

        $this->expectException(InsufficientCreditsException::class);
        $this->wallets->debit($this->company, 1);
    }

    public function test_config_can_allow_an_unlimited_negative_balance(): void
    {
        $this->setConfig('billing.wallet.allow_negative', true);
        $this->setConfig('billing.wallet.overdraft_limit', null);

        $this->wallets->debit($this->company, 1000);

        $this->assertSame(-1000, $this->wallets->balance($this->company));
    }

    public function test_can_afford_follows_the_same_floor(): void
    {
        $this->wallets->credit($this->company, 5);

        $this->assertTrue($this->wallets->canAfford($this->company, 5));
        $this->assertFalse($this->wallets->canAfford($this->company, 6));
        $this->assertTrue($this->wallets->canAfford($this->company, 6, overdraft: 1));
        $this->assertTrue($this->company->canAfford(5));
    }

    public function test_a_full_refund_returns_the_credits_and_is_idempotent(): void
    {
        $this->wallets->credit($this->company, 10);
        $debit = $this->wallets->debit($this->company, 4);

        $refund = $this->wallets->refund($debit);
        $again = $this->wallets->refund($debit);

        $this->assertTrue($refund->is($again));
        $this->assertSame(WalletTransactionType::Refund, $refund->type);
        $this->assertSame(4, $refund->amount);
        $this->assertSame($debit->id, $refund->related_transaction_id);
        $this->assertSame(10, $this->wallets->balance($this->company));
    }

    public function test_partial_refunds_cannot_exceed_what_was_spent(): void
    {
        $this->wallets->credit($this->company, 10);
        $debit = $this->wallets->debit($this->company, 4);

        $this->wallets->refund($debit, 1, 'r1');
        $this->wallets->refund($debit, 2, 'r2');

        $this->assertSame(9, $this->wallets->balance($this->company));

        $this->expectException(InvalidArgumentException::class);
        $this->wallets->refund($debit, 2, 'r3');
    }

    public function test_only_a_debit_can_be_refunded(): void
    {
        $credit = $this->wallets->credit($this->company, 10);

        $this->expectException(InvalidArgumentException::class);
        $this->wallets->refund($credit);
    }

    public function test_an_adjustment_can_add_or_remove_but_not_overdraw_by_default(): void
    {
        $this->wallets->credit($this->company, 10);

        $this->wallets->adjust($this->company, 5, 'Goodwill');
        $this->wallets->adjust($this->company, -15, 'Correction');

        $this->assertSame(0, $this->wallets->balance($this->company));

        $this->expectException(InsufficientCreditsException::class);
        $this->wallets->adjust($this->company, -1, 'Too far');
    }

    public function test_an_adjustment_may_overdraw_when_told_to(): void
    {
        $this->wallets->adjust($this->company, -4, 'Clawback', allowNegative: true);

        $this->assertSame(-4, $this->wallets->balance($this->company));
    }

    public function test_a_zero_adjustment_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->wallets->adjust($this->company, 0, 'Nothing');
    }

    public function test_the_ledger_is_append_only(): void
    {
        $transaction = $this->wallets->credit($this->company, 10);

        try {
            $transaction->description = 'Rewritten';
            $transaction->save();
            $this->fail('Expected ImmutableWalletTransactionException on update.');
        } catch (ImmutableWalletTransactionException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ImmutableWalletTransactionException::class);
        $transaction->delete();
    }

    public function test_the_balance_always_equals_the_sum_of_the_ledger(): void
    {
        $this->wallets->credit($this->company, 100);
        $debit = $this->wallets->debit($this->company, 30);
        $this->wallets->refund($debit, 10, 'part');
        $this->wallets->adjust($this->company, -5, 'Fix');

        $wallet = $this->wallets->wallet($this->company);
        $sum = (int) $wallet->transactions()->sum('amount');
        $last = $wallet->transactions()->orderByDesc('id')->firstOrFail();

        $this->assertSame($wallet->balance, $sum);
        $this->assertSame($wallet->balance, $last->balance_after);
    }

    public function test_the_billable_trait_helpers_use_the_service(): void
    {
        $this->company->addCredits(20, WalletSource::FreeTrial, 'trial', 'Welcome');
        $transaction = $this->company->chargeCredits(3, 'job-1', 'A job');

        $this->assertSame(17, $this->company->walletBalance());
        $this->assertSame('free_trial', WalletTransaction::query()->where('idempotency_key', 'trial')->sole()->source);
        $this->assertSame('usage', $transaction->source);
        $this->assertSame(17, $this->company->wallet()->firstOrFail()->balance);
    }

    public function test_credited_and_debited_events_fire(): void
    {
        Event::fake([WalletCredited::class, WalletDebited::class]);

        $this->wallets->credit($this->company, 10);
        $this->wallets->debit($this->company, 2);

        Event::assertDispatchedTimes(WalletCredited::class, 1);
        Event::assertDispatchedTimes(WalletDebited::class, 1);
    }

    public function test_events_do_not_fire_again_for_an_idempotent_replay(): void
    {
        Event::fake([WalletDebited::class]);

        $this->wallets->credit($this->company, 10);
        $this->wallets->debit($this->company, 2, 'same');
        $this->wallets->debit($this->company, 2, 'same');

        Event::assertDispatchedTimes(WalletDebited::class, 1);
    }

    public function test_low_balance_fires_once_per_crossing_and_rearms_after_a_top_up(): void
    {
        Event::fake([WalletLowBalance::class]);

        $this->wallets->credit($this->company, 100);
        $this->wallets->setLowBalanceThreshold($this->company, 20);

        $this->wallets->debit($this->company, 50);
        Event::assertNotDispatched(WalletLowBalance::class);

        $this->wallets->debit($this->company, 40);
        Event::assertDispatchedTimes(WalletLowBalance::class, 1);

        $this->wallets->debit($this->company, 5);
        Event::assertDispatchedTimes(WalletLowBalance::class, 1);

        $this->wallets->credit($this->company, 100);
        $this->wallets->debit($this->company, 90);
        Event::assertDispatchedTimes(WalletLowBalance::class, 2);
    }

    public function test_low_balance_event_carries_the_threshold_and_balance(): void
    {
        Event::fake([WalletLowBalance::class]);

        $this->wallets->credit($this->company, 10);
        $this->wallets->setLowBalanceThreshold($this->company, 5);
        $this->wallets->debit($this->company, 7);

        Event::assertDispatched(WalletLowBalance::class, fn (WalletLowBalance $event): bool => $event->threshold === 5 && $event->balance === 3 && $event->billable->is($this->company));
    }

    public function test_a_top_up_that_is_still_below_the_threshold_does_not_alert(): void
    {
        Event::fake([WalletLowBalance::class]);

        $this->wallets->setLowBalanceThreshold($this->company, 50);
        $this->wallets->credit($this->company, 10);

        Event::assertNotDispatched(WalletLowBalance::class);
    }

    public function test_the_config_threshold_applies_when_the_wallet_has_none(): void
    {
        Event::fake([WalletLowBalance::class]);
        $this->setConfig('billing.wallet.low_balance_threshold', 5);

        $this->wallets->credit($this->company, 10);
        $this->wallets->debit($this->company, 6);

        Event::assertDispatchedTimes(WalletLowBalance::class, 1);
    }

    public function test_depleted_fires_when_the_balance_reaches_zero(): void
    {
        Event::fake([WalletDepleted::class]);

        $this->wallets->credit($this->company, 3);
        $this->wallets->debit($this->company, 2);
        Event::assertNotDispatched(WalletDepleted::class);

        $this->wallets->debit($this->company, 1);
        Event::assertDispatchedTimes(WalletDepleted::class, 1);
    }

    public function test_wallets_are_separate_per_billable(): void
    {
        $other = Company::create(['name' => 'Other Co']);

        $this->wallets->credit($this->company, 10);

        $this->assertSame(0, $this->wallets->balance($other));
        $this->expectException(InsufficientCreditsException::class);
        $this->wallets->debit($other, 1);
    }
}
