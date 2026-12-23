<?php

declare(strict_types=1);

namespace Moffhub\Billing\Monitoring;

use Carbon\CarbonImmutable;
use Moffhub\Billing\Events\TransferOverdue;
use Moffhub\Billing\Events\TransferWarning;

/**
 * Transfer timeliness: collections must reach the County Revenue Fund (or TSA)
 * account within a day limit. For each collection account the oldest unmoved
 * money is found first in, first out, so a late transfer cannot hide an older
 * balance. The default limit is 5 days (config `billing.monitoring.day_limit`);
 * it is ASSUMED from the Mandera CPAC FY2024/25 audit finding recorded in the
 * tender research, not a quoted regulation.
 *
 * Pure: the host reads statements and instructions into AccountMovements, and
 * listens to TransferOverdue / TransferWarning (dispatched when $dispatch).
 */
final class TransferMonitor
{
    /** @param list<AccountMovements> $accounts */
    public function evaluate(array $accounts, ?string $asOf = null, ?int $dayLimit = null, ?int $warnDaysBefore = null, bool $dispatch = false): TransferReport
    {
        $limit = max(1, $dayLimit ?? $this->config('day_limit', 5));
        $warn = max(0, $warnDaysBefore ?? $this->config('warn_days_before', 1));
        $date = CarbonImmutable::parse($asOf ?? 'now')->startOfDay();
        $rows = [];

        foreach ($accounts as $account) {
            $row = $this->account($account, $date, $limit, $warn);
            $rows[] = $row;

            if ($dispatch && $row->status === TransferStatus::Breach) {
                TransferOverdue::dispatch($row);
            } elseif ($dispatch && $row->status === TransferStatus::Warning) {
                TransferWarning::dispatch($row);
            }
        }

        return new TransferReport($limit, $date->toDateString(), $rows);
    }

    private function account(AccountMovements $account, CarbonImmutable $asOf, int $limit, int $warn): AccountTransferStatus
    {
        $credits = array_values(array_filter($account->credits, static fn (array $c): bool => $c[0] <= $asOf->toDateString()));
        usort($credits, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        $collected = 0;
        $remaining = $account->moved;
        $outstanding = 0;
        $oldest = null;

        foreach ($credits as [$date, $cents]) {
            $collected += $cents;
            $take = min($remaining, $cents);
            $remaining -= $take;
            $left = $cents - $take;

            if ($left > 0) {
                $outstanding += $left;
                $oldest ??= $date;
            }
        }

        $days = $oldest === null ? 0 : (int) CarbonImmutable::parse($oldest)->diffInDays($asOf);

        $status = match (true) {
            $oldest === null => TransferStatus::Ok,
            $days > $limit => TransferStatus::Breach,
            $warn > 0 && $days >= $limit - $warn => TransferStatus::Warning,
            default => TransferStatus::Ok,
        };

        return new AccountTransferStatus($account->accountId, $account->name, $account->accountNumber, $collected, min($account->moved, $collected), $outstanding, $oldest, $days, $status, $account->lastTransferDate, $limit);
    }

    private function config(string $key, int $default): int
    {
        $value = config('billing.monitoring.'.$key, $default);

        return is_numeric($value) ? (int) $value : $default;
    }
}
