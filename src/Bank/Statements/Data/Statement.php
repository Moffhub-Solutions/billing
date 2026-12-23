<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Statements\Data;

use DateTimeImmutable;

/**
 * A statement for one bank account over one period. A single file can hold
 * several (an MT940 file with many :20: blocks, a CAMT.053 with many <Stmt>).
 */
final readonly class Statement
{
    /**
     * @param  list<StatementTransaction>  $transactions
     */
    public function __construct(
        public string $format,
        public ?string $accountIdentifier,
        public array $transactions,
        public ?string $currency = null,
        public ?string $statementId = null,
        public ?string $openingBalance = null,
        public ?string $closingBalance = null,
        public ?DateTimeImmutable $periodFrom = null,
        public ?DateTimeImmutable $periodTo = null,
    ) {}

    public function totalCredits(): string
    {
        return $this->sum(StatementTransaction::CREDIT);
    }

    public function totalDebits(): string
    {
        return $this->sum(StatementTransaction::DEBIT);
    }

    private function sum(string $direction): string
    {
        $cents = 0;

        foreach ($this->transactions as $transaction) {
            if ($transaction->direction === $direction) {
                $cents += (int) round(((float) $transaction->amount) * 100);
            }
        }

        return number_format($cents / 100, 2, '.', '');
    }
}
