<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Statements\Parsers;

use DateTimeImmutable;
use Moffhub\Billing\Bank\Statements\Contracts\StatementParser;
use Moffhub\Billing\Bank\Statements\Data\Statement;
use Moffhub\Billing\Bank\Statements\Data\StatementTransaction;
use Moffhub\Billing\Bank\Statements\Exceptions\StatementParseException;

/**
 * SWIFT MT940 customer statement (SWIFT Standards MT, Category 9).
 *
 * Tags read: :20: transaction reference, :25: account, :28C: statement
 * number, :60F:/:60M: opening balance, :61: statement line, :86: information
 * to the account owner (for the :61: before it), :62F:/:62M: closing balance.
 * Kenyan banks (KCB, Equity, Co-op, Stanbic, NCBA) all issue this layout,
 * sometimes wrapped in the SWIFT {1:}{2:}{4: ... -} envelope, which is
 * stripped.
 */
final class Mt940Parser implements StatementParser
{
    /**
     * :61: value date, optional entry date, debit/credit mark (with R for a
     * reversal), optional funds code, amount, transaction type, customer
     * reference, optional //bank reference, optional supplementary line.
     */
    private const string LINE_PATTERN = '/^(\d{6})(\d{4})?(R?[CD])([A-Z])?([\d,]+)([NSF][A-Z0-9]{3})([^\n]*?)(?:\/\/([^\n]*))?(?:\n(.*))?$/s';

    /** @return array{0: string, 1: string} */
    private static function pair(string $tag, string $value): array
    {
        return [$tag, $value];
    }

    public function format(): string
    {
        return 'mt940';
    }

    public function supports(string $contents): bool
    {
        return preg_match('/^:20:/m', $contents) === 1 && preg_match('/^:61:/m', $contents) === 1
            || (preg_match('/^:20:/m', $contents) === 1 && preg_match('/^:60[FM]:/m', $contents) === 1);
    }

    public function parse(string $contents): array
    {
        $contents = str_replace(["\r\n", "\r"], "\n", $contents);
        $contents = (string) preg_replace('/\{[1-3]:[^}]*\}/', '', $contents);
        $contents = str_replace('{4:', '', $contents);

        $statements = [];

        foreach ($this->splitMessages($contents) as $message) {
            $statements[] = $this->parseMessage($message);
        }

        if ($statements === []) {
            throw StatementParseException::because('MT940', 'no :20: statement block found.');
        }

        return $statements;
    }

    /** @return list<list<array{0: string, 1: string}>> */
    private function splitMessages(string $contents): array
    {
        $messages = [];
        $current = null;
        $tag = null;

        foreach (explode("\n", $contents) as $line) {
            if (trim($line) === '-' || trim($line) === '-}') {
                continue;
            }

            if (preg_match('/^:(\d{2}[A-Z]?):(.*)$/', $line, $m) === 1) {
                if ($m[1] === '20') {
                    if ($current !== null) {
                        $messages[] = $current;
                    }
                    $current = [];
                }

                if ($current === null) {
                    $current = [];
                }

                $current[] = self::pair($m[1], $m[2]);
                $tag = array_key_last($current);

                continue;
            }

            if ($current !== null && $tag !== null && $line !== '') {
                $current[$tag] = self::pair($current[$tag][0], $current[$tag][1]."\n".$line);
            }
        }

        if ($current !== null) {
            $messages[] = $current;
        }

        return $messages;
    }

    /** @param list<array{0: string, 1: string}> $fields */
    private function parseMessage(array $fields): Statement
    {
        $account = null;
        $statementId = null;
        $currency = null;
        $opening = null;
        $closing = null;
        $periodFrom = null;
        $periodTo = null;
        /** @var list<array{line: string, info: string}> $lines */
        $lines = [];

        foreach ($fields as [$tag, $value]) {
            switch ($tag) {
                case '20':
                    $statementId ??= trim($value);
                    break;
                case '25':
                    $account = trim($value);
                    break;
                case '28C':
                    $statementId = trim(($statementId ?? '').'/'.trim($value), '/');
                    break;
                case '60F':
                case '60M':
                    [$opening, $currency, $periodFrom] = $this->balance($value);
                    break;
                case '62F':
                case '62M':
                    [$closing, $closingCurrency, $periodTo] = $this->balance($value);
                    $currency ??= $closingCurrency;
                    break;
                case '61':
                    $lines[] = ['line' => $value, 'info' => ''];
                    break;
                case '86':
                    $last = array_key_last($lines);
                    if ($last !== null && $lines[$last]['info'] === '') {
                        $lines[$last]['info'] = $value;
                    }
                    break;
            }
        }

        $transactions = [];

        foreach ($lines as $line) {
            $transactions[] = $this->transaction($line['line'], $line['info']);
        }

        return new Statement(
            format: 'mt940',
            accountIdentifier: $account,
            transactions: $transactions,
            currency: $currency,
            statementId: $statementId,
            openingBalance: $opening,
            closingBalance: $closing,
            periodFrom: $periodFrom,
            periodTo: $periodTo,
        );
    }

    /** @return array{0: string, 1: string, 2: DateTimeImmutable} */
    private function balance(string $value): array
    {
        if (preg_match('/^([CD])(\d{6})([A-Z]{3})([\d,]+)/', trim($value), $m) !== 1) {
            throw StatementParseException::because('MT940', "unreadable balance '{$value}'.");
        }

        [$amount] = Amount::parse($m[4], commaIsDecimal: true);

        return [($m[1] === 'D' ? '-' : '').$amount, $m[3], $this->date($m[2])];
    }

    private function transaction(string $line, string $info): StatementTransaction
    {
        if (preg_match(self::LINE_PATTERN, trim($line), $m) !== 1) {
            throw StatementParseException::because('MT940', "unreadable :61: line '{$line}'.");
        }

        $valueDate = $this->date($m[1]);
        $bookingDate = null;

        if ($m[2] !== '') {
            // Entry date has no year: take the value date's, rolling over at year end.
            $bookingDate = DateTimeImmutable::createFromFormat('!Ymd', $valueDate->format('Y').$m[2]) ?: null;
            if ($bookingDate !== null && $bookingDate < $valueDate->modify('-6 months')) {
                $bookingDate = $bookingDate->modify('+1 year');
            }
        }

        [$amount] = Amount::parse($m[5], commaIsDecimal: true);
        $mark = $m[3];
        $isReversal = str_starts_with($mark, 'R');
        // RC (reversal of credit) takes money out; RD (reversal of debit) puts it back.
        $direction = match ($mark) {
            'C', 'RD' => StatementTransaction::CREDIT,
            default => StatementTransaction::DEBIT,
        };

        $customerRef = trim($m[7]);
        $bankRef = trim($m[8] ?? '');
        $supplementary = trim($m[9] ?? '');
        $description = trim((string) preg_replace('/\s+/', ' ', str_replace("\n", ' ', $info)));

        return new StatementTransaction(
            valueDate: $valueDate,
            amount: $amount,
            direction: $direction,
            description: $description !== '' ? $description : $supplementary,
            reference: $customerRef !== '' && $customerRef !== 'NONREF' ? $customerRef : null,
            bankReference: $bankRef !== '' ? $bankRef : null,
            bookingDate: $bookingDate,
            counterpartyName: $this->infoField($info, '32') ?? $this->infoField($info, '33'),
            counterpartyAccount: $this->infoField($info, '31'),
            transactionCode: $m[6],
            isReversal: $isReversal,
            raw: [':61:' => $line, ':86:' => $info],
        );
    }

    /**
     * Structured :86: (the ?NN subfield convention many banks use).
     */
    private function infoField(string $info, string $code): ?string
    {
        if (preg_match('/\?'.$code.'([^?]*)/', str_replace("\n", '', $info), $m) === 1) {
            $value = trim($m[1]);

            return $value !== '' ? $value : null;
        }

        return null;
    }

    private function date(string $yymmdd): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!ymd', $yymmdd);

        if ($date === false) {
            throw StatementParseException::because('MT940', "invalid date '{$yymmdd}'.");
        }

        return $date;
    }
}
