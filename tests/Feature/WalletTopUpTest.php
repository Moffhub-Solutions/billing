<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Feature;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Moffhub\Billing\Enums\PaymentStatus;
use Moffhub\Billing\Events\PaymentReceived;
use Moffhub\Billing\Models\Payment;
use Moffhub\Billing\Models\WalletTransaction;
use Moffhub\Billing\Services\WalletService;
use Moffhub\Billing\Services\WalletTopUpService;
use Moffhub\Billing\Services\WebhookSettlement;
use Moffhub\Billing\Tests\BaseTestCase;
use Moffhub\Billing\Tests\Fixtures\Models\Company;
use Moffhub\Billing\Tests\Fixtures\Models\User;

class WalletTopUpTest extends BaseTestCase
{
    protected Company $company;

    protected WalletTopUpService $topUps;

    protected WalletService $wallets;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setConfig('billing.wallet.packs', [
            'small' => ['name' => 'Small', 'credits' => 100, 'price' => 50000, 'currency' => 'KES'],
            'big' => ['name' => 'Big', 'credits' => 1000, 'price' => 400000],
        ]);

        $this->company = Company::create(['name' => 'Top-up Co']);
        $this->topUps = $this->app()->make(WalletTopUpService::class);
        $this->wallets = $this->app()->make(WalletService::class);
    }

    private function settle(Payment $payment, string $status): void
    {
        $this->app()->make(WebhookSettlement::class)->settle('manual', (string) $payment->provider_payment_id, $status);
    }

    public function test_packs_come_from_config_with_a_default_currency(): void
    {
        $packs = $this->topUps->packs();

        $this->assertSame(['small', 'big'], array_keys($packs));
        $this->assertSame(['slug' => 'small', 'name' => 'Small', 'credits' => 100, 'price' => 50000, 'currency' => 'KES'], $packs['small']);
        $this->assertSame('KES', $packs['big']['currency']);
    }

    public function test_starting_a_top_up_creates_a_pending_tagged_payment_and_credits_nothing_yet(): void
    {
        $payment = $this->topUps->start($this->company, 'small', 'manual');

        $this->assertSame(PaymentStatus::PENDING, $payment->status);
        $this->assertSame(50000, $payment->amount);
        $this->assertSame('wallet_topup', $payment->metadata['type'] ?? null);
        $this->assertSame(100, $payment->metadata['credits'] ?? null);
        $this->assertSame('small', $payment->metadata['pack'] ?? null);
        $this->assertSame(0, $this->wallets->balance($this->company));
    }

    public function test_a_completed_payment_credits_the_wallet_exactly_once_even_if_the_webhook_repeats(): void
    {
        $payment = $this->topUps->start($this->company, 'small', 'manual');

        $this->settle($payment, 'completed');
        $this->settle($payment, 'completed');

        $this->assertSame(100, $this->wallets->balance($this->company));

        $credit = WalletTransaction::query()->where('payment_id', $payment->id)->sole();
        $this->assertSame('topup', $credit->source);
        $this->assertSame('payment:'.$payment->id, $credit->idempotency_key);
    }

    public function test_the_payment_received_event_alone_credits_once_however_often_it_fires(): void
    {
        $payment = $this->topUps->start($this->company, 'small', 'manual');
        $payment->forceFill(['status' => PaymentStatus::COMPLETED, 'paid_at' => now()])->save();

        PaymentReceived::dispatch($payment, $this->company, $payment->amount, $payment->currency);
        PaymentReceived::dispatch($payment, $this->company, $payment->amount, $payment->currency);

        $this->assertSame(100, $this->wallets->balance($this->company));
    }

    public function test_a_failed_top_up_credits_nothing(): void
    {
        $payment = $this->topUps->start($this->company, 'small', 'manual');

        $this->settle($payment, 'failed');

        $this->assertSame(0, $this->wallets->balance($this->company));
    }

    public function test_ordinary_payments_do_not_touch_the_wallet(): void
    {
        $payment = new Payment([
            'ulid' => (string) Str::ulid(),
            'amount' => 1000,
            'currency' => 'KES',
            'status' => PaymentStatus::COMPLETED,
            'payment_provider' => 'manual',
        ]);
        $this->company->payments()->save($payment);

        PaymentReceived::dispatch($payment, $this->company, 1000, 'KES');

        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertNull($this->topUps->complete($payment));
        $this->assertNull($this->topUps->reversePayment($payment));
    }

    public function test_a_fully_refunded_top_up_takes_its_credits_back_once(): void
    {
        $payment = $this->topUps->start($this->company, 'small', 'manual');
        $this->settle($payment, 'completed');
        $this->wallets->debit($this->company, 30);

        $this->settle($payment, 'refunded');
        $this->settle($payment, 'refunded');

        $this->assertSame(-30, $this->wallets->balance($this->company));
        $this->assertSame(1, WalletTransaction::query()->where('source', 'refund')->count());
    }

    public function test_a_partial_refund_through_the_api_claws_back_in_proportion_and_a_second_one_the_rest(): void
    {
        $user = User::create(['name' => 'Payer', 'email' => 'payer@example.com', 'company_id' => $this->company->id]);
        $payment = $this->topUps->start($this->company, 'small', 'manual');
        $this->settle($payment, 'completed');

        $this->actingAs($user)->postJson("/api/billing/payments/{$payment->id}/refund", ['amount' => 12500])->assertOk();
        $this->assertSame(75, $this->wallets->balance($this->company));

        $this->actingAs($user)->postJson("/api/billing/payments/{$payment->id}/refund", ['amount' => 37500])->assertOk();
        $this->assertSame(0, $this->wallets->balance($this->company));
    }

    public function test_reversing_a_payment_is_idempotent_by_target(): void
    {
        $payment = $this->topUps->start($this->company, 'small', 'manual');
        $this->settle($payment, 'completed');

        $this->assertNotNull($this->topUps->reversePayment($payment, 25000));
        $this->assertNull($this->topUps->reversePayment($payment, 25000));
        $this->assertSame(50, $this->wallets->balance($this->company));
    }

    public function test_an_unknown_pack_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->topUps->start($this->company, 'nope', 'manual');
    }

    public function test_custom_top_ups_are_off_by_default(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->topUps->start($this->company, null, 'manual', credits: 10, price: 1000);
    }

    public function test_custom_top_ups_work_when_enabled(): void
    {
        $this->setConfig('billing.wallet.allow_custom_topup', true);

        $payment = $this->topUps->start($this->company, null, 'manual', credits: 25, price: 2500);
        $this->settle($payment, 'completed');

        $this->assertSame(25, $this->wallets->balance($this->company));
        $this->assertSame(2500, $payment->amount);
    }

    public function test_a_custom_top_up_needs_credits_and_price(): void
    {
        $this->setConfig('billing.wallet.allow_custom_topup', true);

        $this->expectException(InvalidArgumentException::class);
        $this->topUps->start($this->company, null, 'manual', credits: 25);
    }
}
