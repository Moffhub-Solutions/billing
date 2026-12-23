<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

/**
 * The status of one transfer as a pain.002 reports it.
 *
 * ISO 20022 status codes: ACSC (settlement completed on the debtor side) and
 * ACCC (settlement completed on the creditor side) mean the money moved. RJCT
 * means it did not. Everything else (ACTC, ACCP, ACSP, ACWC, PDNG, PART) is a
 * step on the way and is reported as pending.
 */
final readonly class TransferStatus
{
    public const string COMPLETED = 'completed';

    public const string FAILED = 'failed';

    public const string PENDING = 'pending';

    public function __construct(
        public string $originalMessageId,
        public ?string $originalPaymentInformationId,
        public ?string $originalEndToEndId,
        public string $isoCode,
        public ?string $reasonCode = null,
        public ?string $reasonText = null,
        public ?string $bankReference = null,
    ) {}

    public function outcome(): string
    {
        return match (strtoupper($this->isoCode)) {
            'ACSC', 'ACCC' => self::COMPLETED,
            'RJCT', 'CANC' => self::FAILED,
            default => self::PENDING,
        };
    }

    public function failureReason(): ?string
    {
        if ($this->outcome() !== self::FAILED) {
            return null;
        }

        $parts = array_filter([$this->reasonCode, $this->reasonText], static fn (?string $part): bool => $part !== null && $part !== '');

        return $parts === [] ? 'Rejected by the bank.' : 'Rejected by the bank: '.implode(' ', $parts);
    }
}
