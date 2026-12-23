<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Statements\Data;

use DateTimeImmutable;

/**
 * One booked line on a bank statement, normalised across MT940, CAMT.053 and
 * CSV. Amounts are positive decimal strings (never floats, so nothing is lost
 * in parsing) and the sign lives in $direction.
 */
final readonly class StatementTransaction
{
    public const string CREDIT = 'credit';

    public const string DEBIT = 'debit';

    /**
     * @param  'credit'|'debit'  $direction
     * @param  array<string, string>  $raw  the source fields, kept for the audit trail
     */
    public function __construct(
        public DateTimeImmutable $valueDate,
        public string $amount,
        public string $direction,
        public string $description = '',
        public ?string $reference = null,
        public ?string $bankReference = null,
        public ?DateTimeImmutable $bookingDate = null,
        public ?string $counterpartyName = null,
        public ?string $counterpartyAccount = null,
        public ?string $transactionCode = null,
        public bool $isReversal = false,
        public array $raw = [],
    ) {}

    public function isCredit(): bool
    {
        return $this->direction === self::CREDIT;
    }

    /**
     * A stable fingerprint, so importing the same statement twice does not
     * double the lines.
     */
    public function fingerprint(string $accountIdentifier): string
    {
        return hash('sha256', implode('|', [
            $accountIdentifier,
            $this->valueDate->format('Y-m-d'),
            $this->amount,
            $this->direction,
            (string) $this->reference,
            (string) $this->bankReference,
            $this->description,
        ]));
    }
}
