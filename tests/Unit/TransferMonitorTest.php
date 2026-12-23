<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Illuminate\Support\Facades\Event;
use Moffhub\Billing\Events\TransferOverdue;
use Moffhub\Billing\Events\TransferWarning;
use Moffhub\Billing\Monitoring\AccountMovements;
use Moffhub\Billing\Monitoring\TransferMonitor;
use Moffhub\Billing\Monitoring\TransferStatus;
use Moffhub\Billing\Tests\BaseTestCase;

class TransferMonitorTest extends BaseTestCase
{
    public function test_money_moved_first_in_first_out_leaves_the_newest_outstanding(): void
    {
        $report = (new TransferMonitor)->evaluate([
            new AccountMovements('a1', 'Main', '111', [['2026-12-01', 100000], ['2026-12-03', 50000]], 100000, '2026-12-03'),
        ], '2026-12-04');

        $row = $report->accounts[0];
        $this->assertSame(150000, $row->collected);
        $this->assertSame(50000, $row->outstanding);
        $this->assertSame('2026-12-03', $row->oldestUnmovedDate);
        $this->assertSame(1, $row->daysOutstanding);
        $this->assertSame(TransferStatus::Ok, $row->status);
    }

    public function test_the_limit_defaults_to_five_days_with_a_warning_window(): void
    {
        $monitor = new TransferMonitor;
        $acct = static fn (string $d): AccountMovements => new AccountMovements('a', 'Main', '1', [[$d, 1000]], 0);

        $this->assertSame(TransferStatus::Ok, $monitor->evaluate([$acct('2026-12-01')], '2026-12-03')->accounts[0]->status);
        $this->assertSame(TransferStatus::Warning, $monitor->evaluate([$acct('2026-12-01')], '2026-12-05')->accounts[0]->status);
        $this->assertSame(TransferStatus::Warning, $monitor->evaluate([$acct('2026-12-01')], '2026-12-06')->accounts[0]->status);
        $this->assertSame(TransferStatus::Breach, $monitor->evaluate([$acct('2026-12-01')], '2026-12-07')->accounts[0]->status);
        $this->assertSame(5, $monitor->evaluate([$acct('2026-12-01')], '2026-12-07')->dayLimit);
    }

    public function test_the_limit_and_warning_are_configurable(): void
    {
        config()->set('billing.monitoring.day_limit', 10);
        $report = (new TransferMonitor)->evaluate([new AccountMovements('a', 'Main', '1', [['2026-12-01', 1000]], 0)], '2026-12-08');

        $this->assertSame(TransferStatus::Ok, $report->accounts[0]->status);
        $this->assertSame(TransferStatus::Breach, (new TransferMonitor)->evaluate([new AccountMovements('a', 'Main', '1', [['2026-12-01', 1000]], 0)], '2026-12-08', dayLimit: 3)->accounts[0]->status);
    }

    public function test_fully_moved_and_future_dated_collections_are_fine(): void
    {
        $report = (new TransferMonitor)->evaluate([
            new AccountMovements('a', 'Main', '1', [['2026-11-01', 1000]], 5000),
            new AccountMovements('b', 'Other', '2', [['2026-12-20', 1000]], 0),
        ], '2026-12-04');

        $this->assertSame(TransferStatus::Ok, $report->accounts[0]->status);
        $this->assertSame(1000, $report->accounts[0]->moved, 'moved is capped at what was collected');
        $this->assertSame(0, $report->accounts[1]->collected);
    }

    public function test_events_fire_for_breaches_and_warnings_when_asked(): void
    {
        Event::fake([TransferOverdue::class, TransferWarning::class]);
        $monitor = new TransferMonitor;
        $accounts = [
            new AccountMovements('late', 'Late', '1', [['2026-11-20', 1000]], 0),
            new AccountMovements('soon', 'Soon', '2', [['2026-12-01', 1000]], 0),
            new AccountMovements('ok', 'Ok', '3', [['2026-12-04', 1000]], 0),
        ];

        $monitor->evaluate($accounts, '2026-12-05');
        Event::assertNotDispatched(TransferOverdue::class);

        $report = $monitor->evaluate($accounts, '2026-12-05', dispatch: true);

        Event::assertDispatched(TransferOverdue::class, static fn (TransferOverdue $e): bool => $e->status->accountId === 'late');
        Event::assertDispatched(TransferWarning::class, static fn (TransferWarning $e): bool => $e->status->accountId === 'soon');
        $this->assertSame(1, $report->breaches());
        $this->assertSame(1, $report->warnings());
        $totals = $report->toArray()['totals'];
        $this->assertIsArray($totals);
        $this->assertSame(1, $totals['breaches']);
    }
}
