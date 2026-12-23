<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Moffhub\Billing\Settlement\StatementEntry;
use Moffhub\Billing\Settlement\Sweep;
use Moffhub\Billing\Settlement\SweepMatch;
use Moffhub\Billing\Settlement\SweepMatcher;
use Moffhub\Billing\Tests\BaseTestCase;

class SweepMatcherTest extends BaseTestCase
{
    public function test_a_credit_carrying_the_reference_matches(): void
    {
        $sweep = new Sweep(1, 'SWP-001', 100000, '2026-12-01');
        $credit = new StatementEntry(10, 'credit', 100000, '2026-12-02', 'CBK TSA credit SWP-001');
        $debit = new StatementEntry(11, 'debit', 100000, '2026-12-01', 'Transfer SWP-001');

        $match = (new SweepMatcher)->match($sweep, [$credit], [$debit], '2026-12-02');

        $this->assertSame(SweepMatch::MATCHED, $match->status);
        $this->assertSame(10, $match->credit?->id);
        $this->assertSame(11, $match->debit?->id);
    }

    public function test_the_same_amount_in_the_window_matches_unless_claimed(): void
    {
        $sweep = new Sweep(1, 'SWP-002', 50000, '2026-12-01');
        $matcher = new SweepMatcher;

        $hit = $matcher->match($sweep, [new StatementEntry(1, 'credit', 50000, '2026-12-03')], [], '2026-12-03');
        $this->assertSame(SweepMatch::MATCHED, $hit->status);

        $claimed = $matcher->match($sweep, [new StatementEntry(1, 'credit', 50000, '2026-12-03', claimed: true)], [], '2026-12-03');
        $this->assertSame(SweepMatch::PENDING, $claimed->status);

        $outside = $matcher->match($sweep, [new StatementEntry(1, 'credit', 50000, '2026-12-09')], [], '2026-12-09', overdueDays: 20);
        $this->assertSame(SweepMatch::PENDING, $outside->status);
    }

    public function test_a_different_amount_is_a_difference(): void
    {
        $match = (new SweepMatcher)->match(
            new Sweep(1, 'SWP-003', 100000, '2026-12-01'),
            [new StatementEntry(1, 'credit', 90000, '2026-12-02', 'SWP-003')],
            [],
        );

        $this->assertSame(SweepMatch::DIFFERENCE, $match->status);
        $this->assertSame('Instructed 1000.00, credited 900.00.', $match->note);
    }

    public function test_no_credit_is_pending_then_missing_and_the_summary_counts_them(): void
    {
        $sweep = new Sweep(1, 'SWP-004', 100000, '2026-12-01');
        $matcher = new SweepMatcher;

        $early = $matcher->match($sweep, [], [], '2026-12-02');
        $late = $matcher->match($sweep, [], [], '2026-12-05');

        $this->assertSame(SweepMatch::PENDING, $early->status);
        $this->assertSame(SweepMatch::MISSING, $late->status);
        $this->assertSame(['matched' => 0, 'differences' => 0, 'missing' => 1, 'pending' => 1], $matcher->summarise([$early, $late]));
    }
}
