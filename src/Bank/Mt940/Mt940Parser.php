<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Mt940;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Data\Direction;
use Moffhub\Billing\Bank\Data\Rail;
use Moffhub\Billing\Bank\Data\Statement;
use Moffhub\Billing\Bank\Data\StatementEntry;
use Moffhub\Billing\Bank\Support\Amounts;
use Moffhub\Billing\Bank\Support\Text;

/**
 * Reads a SWIFT MT940 customer statement, the format most Kenyan banks still
 * offer for download from internet banking next to (or instead of) camt.053.
 *
 * Fields used: :20: (reference), :25: (account), :60F:/:60M: (opening
 * balance), :61: (one line per movement), :86: (information to the account
 * owner, the narrative), :62F:/:62M: (closing balance). SWIFT envelope blocks
 * ({1:...}{2:...}{4: ... -}) are stripped; a file with several statements
 * (several :20:) is read as one, its movements in file order.
 *
 * A :61: line is: value date YYMMDD, optional entry date MMDD, C, D, RC or RD,
 * an optional funds code letter, the amount with a comma for the decimal mark,
 * a transaction type (N, S or F and three characters), the account owner's
 * reference, and after // the bank's reference.
 */
final class Mt940Parser
{
    private const string LINE = '/^(\d{6})(\d{4})?(R?[CD])([A-Z])?(\d+(?:,\d{0,2})?)([NSF])([A-Z0-9]{3})(.*)$/';

    public function __construct(
        private readonly ?string $referencePattern = null,
    ) {
        if ($referencePattern !== null && @preg_match($referencePattern, '') === false) {
            throw new InvalidArgumentException('The reference pattern is not a valid regular expression.');
        }
    }

    public static function looksLikeMt940(string $contents): bool
    {
        return preg_match('/(^|\n|\{4:\s*)\s*:20:/', $contents) === 1
            && (str_contains($contents, ':60F:') || str_contains($contents, ':60M:') || str_contains($contents, ':61:'));
    }

    public function parse(string $contents): Statement
    {
        $contents = str_replace(["\r\n", "\r"], "\n", (string) preg_replace('/^\xEF\xBB\xBF/', '', $contents));

        // The text block of a SWIFT envelope, when there is one.
        if (preg_match_all('/\{4:\s*\n?(.*?)\n-\}/s', $contents, $blocks) > 0) {
            $contents = implode("\n", $blocks[1]);
        }

        $fields = $this->fields($contents);

        if ($fields === []) {
            throw new InvalidArgumentException('The file is not an MT940 statement: no fields found.');
        }

        $statementId = null;
        $account = null;
        $currency = null;
        $opening = null;
        $closing = null;
        $from = null;
        $to = null;
        $entries = [];
        $pending = null;

        foreach ($fields as [$tag, $value]) {
            switch ($tag) {
                case '20':
                    $statementId ??= trim($value);

                    break;
                case '25':
                    $account ??= trim($value);

                    break;
                case '60F':
                case '60M':
                    [$balance, $date, $balanceCurrency] = $this->balance($value);
                    $opening ??= $balance;
                    $from ??= $date;
                    $currency ??= $balanceCurrency;

                    break;
                case '61':
                    if ($pending !== null) {
                        $entries[] = $this->entry($pending, null, $currency, count($entries));
                    }

                    $pending = $value;

                    break;
                case '86':
                    if ($pending !== null) {
                        $entries[] = $this->entry($pending, $value, $currency, count($entries));
                        $pending = null;
                    }

                    break;
                case '62F':
                case '62M':
                    if ($pending !== null) {
                        $entries[] = $this->entry($pending, null, $currency, count($entries));
                        $pending = null;
                    }

                    [$balance, $date] = $this->balance($value);
                    $closing = $balance;
                    $to = $date;

                    break;
            }
        }

        if ($pending !== null) {
            $entries[] = $this->entry($pending, null, $currency, count($entries));
        }

        if ($statementId === null) {
            throw new InvalidArgumentException('The MT940 statement has no :20: reference.');
        }

        return new Statement(
            format: 'mt940',
            statementId: $statementId,
            accountNumber: $account,
            currency: $currency,
            fromDate: $from,
            toDate: $to,
            openingBalance: $opening,
            closingBalance: $closing,
            entries: $entries,
        );
    }

    /**
     * Tag and value pairs, continuation lines joined to their field.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function fields(string $contents): array
    {
        /** @var list<array{0: string, 1: string}> $fields */
        $fields = [];

        foreach (explode("\n", $contents) as $line) {
            if (preg_match('/^:(\d{2}[A-Z]?):(.*)$/', $line, $match) === 1) {
                $fields[] = [$match[1], $match[2]];

                continue;
            }

            $last = count($fields) - 1;

            if ($last >= 0 && trim($line) !== '' && trim($line) !== '-') {
                $fields[$last] = [$fields[$last][0], $fields[$last][1]."\n".$line];
            }
        }

        return $fields;
    }

    /**
     * @return array{0: int, 1: string, 2: string}
     */
    private function balance(string $value): array
    {
        if (preg_match('/^([CD])(\d{6})([A-Z]{3})(\d+(?:,\d{0,2})?)/', trim($value), $match) !== 1) {
            throw new InvalidArgumentException('An MT940 balance cannot be read: '.trim($value));
        }

        $amount = Amounts::toMinor($match[4]);

        return [$match[1] === 'D' ? -$amount : $amount, $this->date($match[2]), $match[3]];
    }

    private function entry(string $line, ?string $information, ?string $currency, int $index): StatementEntry
    {
        $lines = explode("\n", $line);
        $first = trim(array_shift($lines));

        if (preg_match(self::LINE, $first, $match) !== 1) {
            throw new InvalidArgumentException('An MT940 :61: line cannot be read: '.$first);
        }

        $valueDate = $this->date($match[1]);
        $bookingDate = $match[2] !== '' ? $this->entryDate($match[1], $match[2]) : $valueDate;
        $mark = $match[3];
        $amount = Amounts::toMinor($match[5]);
        [$ownerReference, $bankReference] = array_pad(explode('//', $match[8], 2), 2, null);
        $ownerReference = Text::nonEmpty($ownerReference);
        $bankReference = Text::nonEmpty($bankReference);

        if ($ownerReference !== null && strtoupper($ownerReference) === 'NONREF') {
            $ownerReference = null;
        }

        $supplementary = Text::nonEmpty(implode(' ', array_map(trim(...), $lines)));
        $narrative = Text::nonEmpty(trim((string) preg_replace('/\s+/', ' ', implode(' ', array_filter([$supplementary, $information], static fn (?string $part): bool => $part !== null)))));

        return new StatementEntry(
            direction: str_ends_with($mark, 'C') ? Direction::Credit : Direction::Debit,
            amount: $amount,
            currency: $currency ?? 'KES',
            bookingDate: $bookingDate,
            valueDate: $valueDate,
            bankReference: $bankReference
                ?? $ownerReference
                ?? 'NOREF-'.strtoupper(substr(hash('sha256', $first.'|'.$index), 0, 20)),
            endToEndId: null,
            accountReference: $this->accountReference($ownerReference, $narrative),
            counterpartyName: null,
            counterpartyAccount: null,
            narrative: $narrative,
            rail: $this->rail($match[7], $narrative),
            reversal: str_starts_with($mark, 'R'),
        );
    }

    private function accountReference(?string $ownerReference, ?string $narrative): ?string
    {
        if ($this->referencePattern !== null) {
            foreach ([$ownerReference, $narrative] as $text) {
                if ($text !== null && preg_match($this->referencePattern, $text, $match) === 1) {
                    return Text::nonEmpty(Text::reference($match[1] ?? $match[0]));
                }
            }

            return null;
        }

        return $ownerReference !== null ? Text::reference($ownerReference) : null;
    }

    private function rail(string $typeCode, ?string $narrative): ?Rail
    {
        $text = strtoupper($typeCode.' '.($narrative ?? ''));

        return match (true) {
            preg_match('/\bPESA ?LINK\b/', $text) === 1 => Rail::PesaLink,
            preg_match('/\bRTGS\b/', $text) === 1 => Rail::Rtgs,
            preg_match('/\bEFT\b/', $text) === 1 => Rail::Eft,
            default => null,
        };
    }

    private function date(string $yymmdd): string
    {
        return '20'.substr($yymmdd, 0, 2).'-'.substr($yymmdd, 2, 2).'-'.substr($yymmdd, 4, 2);
    }

    /**
     * The entry date has no year: it is the value date's year, except across
     * a year end (value 31 December, booked 2 January).
     */
    private function entryDate(string $valueYymmdd, string $mmdd): string
    {
        $year = 2000 + (int) substr($valueYymmdd, 0, 2);
        $valueMonth = (int) substr($valueYymmdd, 2, 2);
        $entryMonth = (int) substr($mmdd, 0, 2);

        if ($valueMonth === 12 && $entryMonth === 1) {
            $year++;
        } elseif ($valueMonth === 1 && $entryMonth === 12) {
            $year--;
        }

        return $year.'-'.substr($mmdd, 0, 2).'-'.substr($mmdd, 2, 2);
    }
}
