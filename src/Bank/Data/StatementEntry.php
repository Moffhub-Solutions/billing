<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

/**
 * One movement on the account, read from a camt.053 or camt.054 entry or an
 * MT940 :61: line. Amounts are in minor units.
 *
 * `bankReference` is the bank's own unique reference for the movement
 * (AcctSvcrRef, else NtryRef, else the MT940 bank reference). `accountReference`
 * is the reference the payer gave (the bill number a citizen typed), read from
 * structured remittance first, then unstructured remittance, then the
 * end-to-end id, and is null when the payer gave none.
 */
final readonly class StatementEntry
{
    public function __construct(
        public Direction $direction,
        public int $amount,
        public string $currency,
        public string $bookingDate,
        public ?string $valueDate,
        public string $bankReference,
        public ?string $endToEndId = null,
        public ?string $accountReference = null,
        public ?string $counterpartyName = null,
        public ?string $counterpartyAccount = null,
        public ?string $narrative = null,
        public ?Rail $rail = null,
        public bool $reversal = false,
        public string $status = 'BOOK',
    ) {}

    /**
     * Every piece of text a person or a bank attached to this movement, for
     * looking a reference up in it (a deposit slip number, a batch id).
     */
    public function searchableText(): string
    {
        return strtoupper(implode(' ', array_filter([
            $this->bankReference,
            $this->endToEndId,
            $this->accountReference,
            $this->counterpartyName,
            $this->narrative,
        ], static fn (?string $part): bool => $part !== null && $part !== '')));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'direction' => $this->direction->value,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'booking_date' => $this->bookingDate,
            'value_date' => $this->valueDate,
            'bank_reference' => $this->bankReference,
            'end_to_end_id' => $this->endToEndId,
            'account_reference' => $this->accountReference,
            'counterparty_name' => $this->counterpartyName,
            'counterparty_account' => $this->counterpartyAccount,
            'narrative' => $this->narrative,
            'rail' => $this->rail?->value,
            'reversal' => $this->reversal,
            'status' => $this->status,
        ];
    }
}
