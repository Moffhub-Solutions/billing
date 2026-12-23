<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Statements\Parsers;

use DateTimeImmutable;
use Moffhub\Billing\Bank\Statements\Contracts\StatementParser;
use Moffhub\Billing\Bank\Statements\Data\Statement;
use Moffhub\Billing\Bank\Statements\Data\StatementTransaction;
use Moffhub\Billing\Bank\Statements\Exceptions\StatementParseException;

/**
 * Bank CSV exports (internet banking "download as CSV").
 *
 * There is no standard layout, so columns are found by header name, using the
 * names Kenyan banks print (Transaction Date, Value Date, Narrative,
 * Particulars, Money In, Money Out, Credit, Debit, Reference, Cheque No). A
 * caller can pass an explicit header map for a bank that uses other names.
 * Either a single signed Amount column or separate Credit/Debit columns work.
 */
final class CsvStatementParser implements StatementParser
{
    /** @var array<string, list<string>> */
    private const array DEFAULT_HEADERS = [
        'value_date' => ['value date', 'valuedate', 'value_date', 'date', 'transaction date', 'txn date', 'posting date', 'tran date', 'trans date'],
        'booking_date' => ['booking date', 'book date', 'posted date', 'entry date'],
        'description' => ['description', 'narrative', 'narration', 'particulars', 'details', 'transaction details', 'remarks'],
        'reference' => ['reference', 'ref', 'customer reference', 'transaction reference', 'cheque no', 'cheque number', 'ref no', 'reference number'],
        'bank_reference' => ['bank reference', 'bank ref', 'transaction id', 'trans id'],
        'credit' => ['credit', 'credits', 'money in', 'deposit', 'deposits', 'paid in', 'cr', 'credit amount'],
        'debit' => ['debit', 'debits', 'money out', 'withdrawal', 'withdrawals', 'paid out', 'dr', 'debit amount'],
        'amount' => ['amount', 'transaction amount', 'amt'],
        'counterparty' => ['payer', 'counterparty', 'beneficiary', 'name', 'customer name'],
    ];

    private const array DATE_FORMATS = ['!Y-m-d', '!d/m/Y', '!d-m-Y', '!d.m.Y', '!d-M-Y', '!d M Y', '!d/m/y', '!Y/m/d', '!d-M-y', '!Ymd'];

    /**
     * @param  array<string, list<string>>  $headers  overrides for DEFAULT_HEADERS, keyed by field
     */
    public function __construct(
        private readonly array $headers = [],
        private readonly ?string $accountIdentifier = null,
    ) {}

    public function format(): string
    {
        return 'csv';
    }

    public function supports(string $contents): bool
    {
        $first = strtolower(strtok(ltrim($contents, "\xEF\xBB\xBF"), "\n") ?: '');

        return substr_count($first, ',') + substr_count($first, ';') + substr_count($first, "\t") >= 2
            && preg_match('/date/', $first) === 1;
    }

    public function parse(string $contents): array
    {
        $contents = ltrim(str_replace(["\r\n", "\r"], "\n", $contents), "\xEF\xBB\xBF");
        $lines = array_values(array_filter(explode("\n", $contents), static fn (string $line): bool => trim($line) !== ''));

        if (count($lines) < 1) {
            throw StatementParseException::because('CSV', 'the file is empty.');
        }

        $delimiter = $this->delimiter($lines[0]);
        [$headerIndex, $columns] = $this->findHeader($lines, $delimiter);

        if (! isset($columns['value_date']) || (! isset($columns['amount']) && ! isset($columns['credit']) && ! isset($columns['debit']))) {
            throw StatementParseException::because('CSV', 'no date and amount (or credit/debit) columns were found in the header.');
        }

        $transactions = [];

        foreach (array_slice($lines, $headerIndex + 1) as $number => $line) {
            $row = str_getcsv($line, $delimiter, '"', '');
            $transaction = $this->row($row, $columns, $headerIndex + $number + 2);

            if ($transaction !== null) {
                $transactions[] = $transaction;
            }
        }

        return [new Statement(format: 'csv', accountIdentifier: $this->accountIdentifier, transactions: $transactions)];
    }

    private function delimiter(string $line): string
    {
        $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /**
     * Banks often put a few lines of account details above the table, so the
     * header is the first row (of the first ten) that names a date column.
     *
     * @param  list<string>  $lines
     * @return array{0: int, 1: array<string, int>}
     */
    private function findHeader(array $lines, string $delimiter): array
    {
        $headers = array_merge(self::DEFAULT_HEADERS, $this->headers);

        foreach (array_slice($lines, 0, 10) as $index => $line) {
            $cells = array_map(
                static fn (?string $cell): string => strtolower(trim((string) $cell, " \t\"")),
                str_getcsv($line, $delimiter, '"', ''),
            );
            $columns = [];

            foreach ($headers as $field => $names) {
                foreach ($cells as $position => $cell) {
                    if (in_array($cell, $names, true) && ! in_array($position, $columns, true)) {
                        $columns[$field] = $position;
                        break;
                    }
                }
            }

            if (isset($columns['value_date'])) {
                return [$index, $columns];
            }
        }

        return [0, []];
    }

    /**
     * @param  array<int, string|null>  $row
     * @param  array<string, int>  $columns
     */
    private function row(array $row, array $columns, int $lineNumber): ?StatementTransaction
    {
        $cell = static fn (string $field): string => isset($columns[$field]) ? trim((string) ($row[$columns[$field]] ?? '')) : '';

        $dateText = $cell('value_date');
        if ($dateText === '') {
            return null;
        }

        $valueDate = $this->date($dateText);
        if ($valueDate === null) {
            // Summary rows ("Closing balance", "Total") carry no date.
            return null;
        }

        if (isset($columns['credit']) || isset($columns['debit'])) {
            [$credit] = Amount::parse($cell('credit'));
            [$debit] = Amount::parse($cell('debit'));
            if ((float) $credit > 0) {
                [$amount, $direction] = [$credit, StatementTransaction::CREDIT];
            } elseif ((float) $debit > 0) {
                [$amount, $direction] = [$debit, StatementTransaction::DEBIT];
            } else {
                return null;
            }
        } else {
            [$amount, $negative] = Amount::parse($cell('amount'));
            if ((float) $amount === 0.0) {
                return null;
            }
            $direction = $negative ? StatementTransaction::DEBIT : StatementTransaction::CREDIT;
        }

        $raw = [];
        foreach ($columns as $field => $position) {
            $raw[$field] = (string) ($row[$position] ?? '');
        }
        $raw['line'] = (string) $lineNumber;

        $booking = $cell('booking_date');

        return new StatementTransaction(
            valueDate: $valueDate,
            amount: $amount,
            direction: $direction,
            description: $cell('description'),
            reference: $cell('reference') !== '' ? $cell('reference') : null,
            bankReference: $cell('bank_reference') !== '' ? $cell('bank_reference') : null,
            bookingDate: $booking !== '' ? $this->date($booking) : null,
            counterpartyName: $cell('counterparty') !== '' ? $cell('counterparty') : null,
            raw: $raw,
        );
    }

    private function date(string $value): ?DateTimeImmutable
    {
        $value = trim($value);

        foreach (self::DATE_FORMATS as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();

            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date;
            }
        }

        // Date with a time part: "2026-11-30 14:02:11" or "30/11/2026 14:02".
        $datePart = explode(' ', $value)[0];
        if ($datePart !== $value) {
            return $this->date($datePart);
        }

        return null;
    }
}
