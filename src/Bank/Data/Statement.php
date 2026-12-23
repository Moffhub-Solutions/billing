<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

use DateTimeImmutable;
use Moffhub\Billing\Bank\Statements\Data\Statement as ReconciliationStatement;
use Moffhub\Billing\Bank\Statements\Data\StatementTransaction;

/**
 * A bank statement (camt.053 or MT940) or a notification (camt.054), reduced
 * to what reconciliation needs.
 */
final readonly class Statement
{
    /**
     * @param  'camt.053'|'camt.054'|'mt940'  $format
     * @param  list<StatementEntry>  $entries
     */
    public function __construct(
        public string $format,
        public string $statementId,
        public ?string $accountNumber,
        public ?string $currency,
        public ?string $fromDate,
        public ?string $toDate,
        public ?int $openingBalance,
        public ?int $closingBalance,
        public array $entries,
    ) {}

    /**
     * @return list<StatementEntry>
     */
    public function credits(): array
    {
        return array_values(array_filter($this->entries, static fn (StatementEntry $entry): bool => $entry->direction === Direction::Credit));
    }

    /**
     * The same statement in the reconciliation model (decimal string amounts,
     * transaction lines) that StatementReader produces from an uploaded file,
     * so a statement fetched over host-to-host and one uploaded by hand feed
     * the same import.
     */
    public function toReconciliation(): ReconciliationStatement
    {
        $transactions = array_map(static fn (StatementEntry $e): StatementTransaction => new StatementTransaction(
            valueDate: new DateTimeImmutable($e->valueDate ?? $e->bookingDate),
            amount: number_format($e->amount / 100, 2, '.', ''),
            direction: $e->direction === Direction::Credit ? StatementTransaction::CREDIT : StatementTransaction::DEBIT,
            description: (string) $e->narrative,
            reference: $e->accountReference ?? $e->endToEndId,
            bankReference: $e->bankReference,
            bookingDate: new DateTimeImmutable($e->bookingDate),
            counterpartyName: $e->counterpartyName,
            counterpartyAccount: $e->counterpartyAccount,
            isReversal: $e->reversal,
        ), $this->entries);

        return new ReconciliationStatement(
            format: $this->format,
            accountIdentifier: $this->accountNumber,
            transactions: $transactions,
            currency: $this->currency,
            statementId: $this->statementId,
            openingBalance: $this->openingBalance !== null ? number_format($this->openingBalance / 100, 2, '.', '') : null,
            closingBalance: $this->closingBalance !== null ? number_format($this->closingBalance / 100, 2, '.', '') : null,
            periodFrom: $this->fromDate !== null ? new DateTimeImmutable($this->fromDate) : null,
            periodTo: $this->toDate !== null ? new DateTimeImmutable($this->toDate) : null,
        );
    }
}
