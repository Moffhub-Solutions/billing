<?php

declare(strict_types=1);

namespace Moffhub\Billing\Monitoring;

/** The timeliness of one account. Amounts are minor units. */
final readonly class AccountTransferStatus
{
    public function __construct(
        public string $accountId,
        public string $name,
        public string $accountNumber,
        public int $collected,
        public int $moved,
        public int $outstanding,
        public ?string $oldestUnmovedDate,
        public int $daysOutstanding,
        public TransferStatus $status,
        public ?string $lastTransferDate,
        public int $dayLimit,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'account_id' => $this->accountId,
            'name' => $this->name,
            'account_number' => $this->accountNumber,
            'collected' => $this->collected / 100,
            'moved' => $this->moved / 100,
            'outstanding' => $this->outstanding / 100,
            'oldest_unmoved_date' => $this->oldestUnmovedDate,
            'days_outstanding' => $this->daysOutstanding,
            'status' => $this->status->value,
            'last_transfer_date' => $this->lastTransferDate,
        ];
    }
}
