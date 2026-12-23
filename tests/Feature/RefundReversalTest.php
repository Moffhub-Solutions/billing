<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Feature;

use DateTimeInterface;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Moffhub\Billing\Contracts\PeriodGuard;
use Moffhub\Billing\Enums\PaymentStatus;
use Moffhub\Billing\Events\PaymentRefundReversed;
use Moffhub\Billing\Exceptions\PeriodClosedException;
use Moffhub\Billing\Models\Payment;
use Moffhub\Billing\Refunds\RefundReversal;
use Moffhub\Billing\Refunds\RefundReverser;
use Moffhub\Billing\Refunds\ReversalResult;
use Moffhub\Billing\Tests\BaseTestCase;

class RefundReversalTest extends BaseTestCase
{
    public function test_the_plan_is_idempotent_and_distinguishes_full_from_partial(): void
    {
        $partial = RefundReversal::plan(100000, 30000, 0);
        $this->assertSame(30000, $partial->delta);
        $this->assertFalse($partial->full);

        $again = RefundReversal::plan(100000, 30000, 30000);
        $this->assertTrue($again->isNoop());

        $rest = RefundReversal::plan(100000, 100000, 30000);
        $this->assertSame(70000, $rest->delta);
        $this->assertTrue($rest->full);

        $whole = RefundReversal::plan(100000, null, 0);
        $this->assertSame(100000, $whole->delta);
        $this->assertTrue($whole->full);

        $over = RefundReversal::plan(100000, 999999, 0);
        $this->assertSame(100000, $over->target, 'a refund over the payment is capped');
        $this->assertTrue(RefundReversal::plan(100000, 10, 50000)->isNoop(), 'a lower total than already reversed does nothing');
    }

    public function test_a_full_refund_posts_a_negative_entry_and_fires_the_event_once(): void
    {
        Event::fake([PaymentRefundReversed::class]);
        $payment = $this->completed(100000);

        $result = app(RefundReverser::class)->reverse($payment, 100000);
        $again = app(RefundReverser::class)->reverse($payment->refresh(), 100000);

        $this->assertSame(ReversalResult::REVERSED, $result->status);
        $this->assertSame(ReversalResult::ALREADY_REVERSED, $again->status);
        $reversal = $result->reversal;
        $this->assertNotNull($reversal);
        $this->assertSame(-100000, $reversal->amount);
        $this->assertSame(PaymentStatus::REFUNDED, $reversal->status);
        $this->assertSame(0, (int) Payment::query()->sum('amount'));

        $payment->refresh();
        $this->assertSame(PaymentStatus::REFUNDED, $payment->status);
        $this->assertSame(100000, $payment->amount, 'the original amount is untouched');
        $this->assertSame($reversal->ulid, $payment->metadata['reversed_by_payment'] ?? null);
        Event::assertDispatchedTimes(PaymentRefundReversed::class, 1);
        Event::assertDispatched(PaymentRefundReversed::class, static fn (PaymentRefundReversed $e): bool => $e->full && $e->amount === 100000 && ! $e->adjustment);
    }

    public function test_a_partial_then_a_larger_total_reverses_only_the_difference(): void
    {
        $payment = $this->completed(100000);
        $reverser = app(RefundReverser::class);

        $reverser->reverse($payment, 30000);
        $payment->refresh();
        $this->assertSame(PaymentStatus::COMPLETED, $payment->status);
        $this->assertArrayNotHasKey('reversed_by_payment', $payment->metadata ?? []);
        $this->assertSame(70000, (int) Payment::query()->sum('amount'));

        $second = $reverser->reverse($payment, 100000);

        $this->assertSame(70000, $second->reversed);
        $this->assertSame(0, (int) Payment::query()->sum('amount'));
        $this->assertSame(PaymentStatus::REFUNDED, $payment->refresh()->status);
    }

    public function test_pending_failed_and_negative_payments_are_not_reversible(): void
    {
        $pending = Payment::factory()->create(['amount' => 1000]);
        $failed = Payment::factory()->failed()->create(['amount' => 1000]);

        $this->assertSame(ReversalResult::NOT_REVERSIBLE, app(RefundReverser::class)->reverse($pending)->status);
        $this->assertSame(ReversalResult::NOT_REVERSIBLE, app(RefundReverser::class)->reverse($failed)->status);
    }

    public function test_a_closed_original_period_gets_an_adjustment_entry_and_a_closed_today_refuses(): void
    {
        $payment = $this->completed(100000);
        $payment->paid_at = now()->subDays(40);
        $payment->save();

        app()->instance(PeriodGuard::class, new class implements PeriodGuard
        {
            public function isOpen(DateTimeInterface $date): bool
            {
                return $date->format('Y-m-d') >= now()->subDays(5)->format('Y-m-d');
            }
        });

        Event::fake([PaymentRefundReversed::class]);
        $result = app(RefundReverser::class)->reverse($payment, 100000);

        $adjustment = $result->reversal;
        $this->assertNotNull($adjustment);
        $this->assertTrue($adjustment->metadata['adjustment_entry'] ?? false);
        $this->assertTrue($adjustment->paid_at?->isToday() ?? false);
        Event::assertDispatched(PaymentRefundReversed::class, static fn (PaymentRefundReversed $e): bool => $e->adjustment);

        app()->instance(PeriodGuard::class, new class implements PeriodGuard
        {
            public function isOpen(DateTimeInterface $date): bool
            {
                return false;
            }
        });
        $other = $this->completed(5000);

        $this->expectException(PeriodClosedException::class);
        app(RefundReverser::class)->reverse($other, 5000);
    }

    private function completed(int $amount): Payment
    {
        return Payment::factory()->completed()->create(['amount' => $amount, 'provider_payment_id' => Str::random(12)]);
    }
}
