<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

use Carbon\CarbonImmutable;

/**
 * Matches a sweep (settlement instruction to a Treasury Single Account or
 * County Revenue Fund account) with statement lines. A sweep matches a credit
 * on the target account carrying its reference (or the dispatcher's), else the
 * same amount inside the window and not claimed by another sweep. A different
 * amount is a difference, never silently accepted; no credit after the overdue
 * days is "missing". Pure: the host loads the candidate lines and applies the
 * result. Statement parsing (MT940, CAMT.053) stays with the statement reader.
 */
final class SweepMatcher
{
    /**
     * @param  list<StatementEntry>  $targetCandidates  statement lines of the target account
     * @param  list<StatementEntry>  $sourceCandidates  statement lines of the source account
     */
    public function match(Sweep $sweep, array $targetCandidates, array $sourceCandidates, ?string $asOf = null, int $windowDays = 3, int $overdueDays = 2): SweepMatch
    {
        $credit = $this->find($sweep, $targetCandidates, 'credit', $windowDays);
        $debit = $this->find($sweep, $sourceCandidates, 'debit', $windowDays);

        if ($credit === null) {
            $today = CarbonImmutable::parse($asOf ?? 'now')->startOfDay();
            $late = $today->greaterThan(CarbonImmutable::parse($sweep->valueDate)->addDays($overdueDays));

            return new SweepMatch($late ? SweepMatch::MISSING : SweepMatch::PENDING, null, $debit, $late ? 'No credit on the target account statement.' : null);
        }

        if ($credit->amount === $sweep->amount) {
            return new SweepMatch(SweepMatch::MATCHED, $credit, $debit, null);
        }

        return new SweepMatch(SweepMatch::DIFFERENCE, $credit, $debit, sprintf('Instructed %s, credited %s.', number_format($sweep->amount / 100, 2, '.', ''), number_format($credit->amount / 100, 2, '.', '')));
    }

    /**
     * Report totals for a set of outcomes.
     *
     * @param  list<SweepMatch>  $matches
     * @return array{matched: int, differences: int, missing: int, pending: int}
     */
    public function summarise(array $matches): array
    {
        $out = ['matched' => 0, 'differences' => 0, 'missing' => 0, 'pending' => 0];

        foreach ($matches as $m) {
            $out[match ($m->status) {
                SweepMatch::MATCHED => 'matched',
                SweepMatch::DIFFERENCE => 'differences',
                SweepMatch::MISSING => 'missing',
                default => 'pending',
            }]++;
        }

        return $out;
    }

    /** @param list<StatementEntry> $candidates */
    private function find(Sweep $sweep, array $candidates, string $direction, int $window): ?StatementEntry
    {
        $open = array_values(array_filter($candidates, static fn (StatementEntry $e): bool => $e->direction === $direction && ! $e->claimed));

        foreach (array_filter([$sweep->reference, $sweep->dispatcherReference]) as $needle) {
            foreach ($open as $entry) {
                if (str_contains($entry->description, $needle) || str_contains($entry->reference, $needle) || $entry->bankReference === $needle) {
                    return $entry;
                }
            }
        }

        $from = CarbonImmutable::parse($sweep->valueDate)->startOfDay();
        $to = $from->addDays($window);
        $best = null;

        foreach ($open as $entry) {
            $date = CarbonImmutable::parse($entry->valueDate)->startOfDay();

            if ($entry->amount === $sweep->amount && $date->greaterThanOrEqualTo($from) && $date->lessThanOrEqualTo($to)
                && ($best === null || $date->lessThan(CarbonImmutable::parse($best->valueDate)))) {
                $best = $entry;
            }
        }

        return $best;
    }
}
