<?php

declare(strict_types=1);

namespace Moffhub\Billing\Monitoring;

final readonly class TransferReport
{
    /** @param list<AccountTransferStatus> $accounts */
    public function __construct(public int $dayLimit, public string $asOf, public array $accounts) {}

    public function breaches(): int
    {
        return count(array_filter($this->accounts, static fn (AccountTransferStatus $a): bool => $a->status === TransferStatus::Breach));
    }

    public function warnings(): int
    {
        return count(array_filter($this->accounts, static fn (AccountTransferStatus $a): bool => $a->status === TransferStatus::Warning));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $sum = fn (callable $f): int => (int) array_sum(array_map($f, $this->accounts));

        return [
            'day_limit' => $this->dayLimit,
            'as_of' => $this->asOf,
            'accounts' => array_map(static fn (AccountTransferStatus $a): array => $a->toArray(), $this->accounts),
            'totals' => [
                'collected' => $sum(static fn (AccountTransferStatus $a): int => $a->collected) / 100,
                'moved' => $sum(static fn (AccountTransferStatus $a): int => $a->moved) / 100,
                'outstanding' => $sum(static fn (AccountTransferStatus $a): int => $a->outstanding) / 100,
                'breaches' => $this->breaches(),
                'warnings' => $this->warnings(),
            ],
        ];
    }
}
