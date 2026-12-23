<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Iso20022;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use Moffhub\Billing\Bank\Data\Direction;
use Moffhub\Billing\Bank\Data\Rail;
use Moffhub\Billing\Bank\Data\Statement;
use Moffhub\Billing\Bank\Data\StatementEntry;
use Moffhub\Billing\Bank\Support\Amounts;
use Moffhub\Billing\Bank\Support\Text;

/**
 * Reads the bank-to-customer cash management messages:
 *
 * - camt.053 (BkToCstmrStmt), the end of day account statement, imported for
 *   reconciliation;
 * - camt.054 (BkToCstmrDbtCdtNtfctn), the debit and credit notification a bank
 *   pushes when money moves, received as a webhook.
 *
 * Both carry entries (Ntry) of the same shape. An entry booked as a batch
 * (several TxDtls) is split into one movement per transaction, each with its
 * own amount, so a bulk credit of many citizen payments reconciles per bill.
 * Versions .001.02 to .001.08 are read alike (Sts as text or as Sts/Cd, related
 * parties with or without the Pty wrapper).
 */
final class CamtParser
{
    /**
     * @param  string|null  $referencePattern  a regular expression that finds the
     *                                         payer's reference (a bill number) in free remittance text; group 1 when
     *                                         it has one, else the whole match
     */
    public function __construct(
        private readonly ?string $referencePattern = null,
    ) {
        if ($referencePattern !== null && @preg_match($referencePattern, '') === false) {
            throw new InvalidArgumentException('The reference pattern is not a valid regular expression.');
        }
    }

    /**
     * @return 'camt.053'|'camt.054'|null
     */
    public static function kind(DOMDocument $document): ?string
    {
        return match (Xml::messageRoot($document)->localName) {
            'BkToCstmrStmt' => 'camt.053',
            'BkToCstmrDbtCdtNtfctn' => 'camt.054',
            default => null,
        };
    }

    public function parse(string $xml): Statement
    {
        return $this->parseDocument(Xml::load($xml));
    }

    public function parseDocument(DOMDocument $document): Statement
    {
        $kind = self::kind($document);

        if ($kind === null) {
            throw new InvalidArgumentException('Not a camt.053 statement or a camt.054 notification.');
        }

        $message = Xml::messageRoot($document);
        $reports = Xml::all($message, $kind === 'camt.053' ? 'Stmt' : 'Ntfctn');

        if ($reports === []) {
            throw new InvalidArgumentException(sprintf('The %s carries no %s.', $kind, $kind === 'camt.053' ? 'statement' : 'notification'));
        }

        $entries = [];
        $first = $reports[0];

        foreach ($reports as $report) {
            foreach (Xml::all($report, 'Ntry') as $index => $entry) {
                array_push($entries, ...$this->entries($entry, $index));
            }
        }

        return new Statement(
            format: $kind,
            statementId: Xml::text($first, 'Id') ?? (Xml::text($message, 'GrpHdr/MsgId') ?? ''),
            accountNumber: Xml::firstText($first, 'Acct/Id/Othr/Id', 'Acct/Id/IBAN'),
            currency: Xml::text($first, 'Acct/Ccy'),
            fromDate: $this->day(Xml::text($first, 'FrToDt/FrDtTm')),
            toDate: $this->day(Xml::text($first, 'FrToDt/ToDtTm')),
            openingBalance: $this->balance($first, ['OPBD', 'PRCD', 'ITBD']),
            closingBalance: $this->balance($first, ['CLBD', 'CLAV']),
            entries: $entries,
        );
    }

    /**
     * @return list<StatementEntry>
     */
    private function entries(DOMElement $entry, int $index): array
    {
        $direction = Direction::fromIso(Xml::text($entry, 'CdtDbtInd') ?? '');

        if (! $direction instanceof Direction) {
            throw new InvalidArgumentException('An entry has no credit or debit indicator.');
        }

        $amountElement = Xml::first($entry, 'Amt');

        if (! $amountElement instanceof DOMElement) {
            throw new InvalidArgumentException('An entry has no amount.');
        }

        $currency = strtoupper($amountElement->getAttribute('Ccy'));
        $amount = Amounts::toMinor($amountElement->textContent);
        $bookingDate = Xml::date($entry, 'BookgDt') ?? Xml::date($entry, 'ValDt');

        if ($bookingDate === null) {
            throw new InvalidArgumentException('An entry has no booking or value date.');
        }

        $valueDate = Xml::date($entry, 'ValDt');
        $entryReference = Xml::firstText($entry, 'AcctSvcrRef', 'NtryRef');
        $status = strtoupper(Xml::firstText($entry, 'Sts/Cd', 'Sts') ?? 'BOOK');
        $reversal = strtolower(Xml::text($entry, 'RvslInd') ?? 'false') === 'true';
        $entryNarrative = Xml::text($entry, 'AddtlNtryInf');
        $rail = $this->rail(Xml::firstText($entry, 'BkTxCd/Prtry/Cd', 'BkTxCd/Domn/Fmly/SubFmlyCd'), $entryNarrative);

        $transactions = Xml::all($entry, 'NtryDtls/TxDtls');
        $split = count($transactions) > 1;
        $movements = [];

        foreach ($transactions === [] ? [null] : $transactions as $position => $transaction) {
            $transactionAmount = $amount;

            if ($split && $transaction instanceof DOMElement) {
                $text = Xml::firstText($transaction, 'AmtDtls/TxAmt/Amt', 'Amt', 'AmtDtls/InstdAmt/Amt');

                if ($text === null) {
                    throw new InvalidArgumentException('A batch entry has a transaction without its own amount.');
                }

                $transactionAmount = Amounts::toMinor($text);
            }

            $transactionReference = $transaction instanceof DOMElement ? Xml::firstText($transaction, 'Refs/AcctSvcrRef', 'Refs/TxId') : null;
            $bankReference = $transactionReference
                ?? ($entryReference !== null ? ($split ? $entryReference.'/'.($position + 1) : $entryReference) : null);

            if ($bankReference === null) {
                // No reference from the bank at all: derived from what is
                // there, so the same entry imported twice is recognised.
                $bankReference = 'NOREF-'.strtoupper(substr(hash('sha256', implode('|', [$bookingDate, $direction->value, $transactionAmount, $currency, $index, $position])), 0, 20));
            }

            $endToEnd = $transaction instanceof DOMElement ? Xml::text($transaction, 'Refs/EndToEndId') : null;

            if ($endToEnd !== null && strtoupper($endToEnd) === 'NOTPROVIDED') {
                $endToEnd = null;
            }

            $party = $direction === Direction::Credit ? 'Dbtr' : 'Cdtr';
            $structured = $transaction instanceof DOMElement ? Xml::text($transaction, 'RmtInf/Strd/CdtrRefInf/Ref') : null;
            $unstructured = $transaction instanceof DOMElement ? $this->unstructured($transaction) : null;
            $transactionNarrative = $transaction instanceof DOMElement ? Xml::text($transaction, 'AddtlTxInf') : null;
            $narrative = Text::nonEmpty(implode(' ', array_filter([$unstructured, $transactionNarrative, $entryNarrative], static fn (?string $part): bool => $part !== null)));

            $movements[] = new StatementEntry(
                direction: $direction,
                amount: $transactionAmount,
                currency: $currency,
                bookingDate: $bookingDate,
                valueDate: $valueDate,
                bankReference: $bankReference,
                endToEndId: $endToEnd,
                accountReference: $this->accountReference($structured, $unstructured, $endToEnd, $narrative),
                counterpartyName: $transaction instanceof DOMElement
                    ? Xml::firstText($transaction, "RltdPties/{$party}/Nm", "RltdPties/{$party}/Pty/Nm")
                    : null,
                counterpartyAccount: $transaction instanceof DOMElement
                    ? Xml::firstText($transaction, "RltdPties/{$party}Acct/Id/Othr/Id", "RltdPties/{$party}Acct/Id/IBAN")
                    : null,
                narrative: $narrative,
                rail: $rail,
                reversal: $reversal,
                status: $status,
            );
        }

        return $movements;
    }

    private function unstructured(DOMElement $transaction): ?string
    {
        $lines = [];

        foreach (Xml::all($transaction, 'RmtInf/Ustrd') as $line) {
            $text = trim($line->textContent);

            if ($text !== '') {
                $lines[] = $text;
            }
        }

        return $lines === [] ? null : implode(' ', $lines);
    }

    /**
     * The reference the payer gave. A configured pattern looks for it in every
     * piece of text; without one, the structured creditor reference, then the
     * unstructured remittance, then the end-to-end id.
     */
    private function accountReference(?string $structured, ?string $unstructured, ?string $endToEnd, ?string $narrative): ?string
    {
        if ($this->referencePattern !== null) {
            foreach ([$structured, $unstructured, $narrative, $endToEnd] as $text) {
                if ($text !== null && preg_match($this->referencePattern, $text, $match) === 1) {
                    return Text::nonEmpty(Text::reference($match[1] ?? $match[0]));
                }
            }

            return null;
        }

        foreach ([$structured, $unstructured, $endToEnd] as $text) {
            if ($text !== null && Text::reference($text) !== '') {
                return Text::reference($text);
            }
        }

        return null;
    }

    private function rail(?string $code, ?string $narrative): ?Rail
    {
        $text = strtoupper(($code ?? '').' '.($narrative ?? ''));

        return match (true) {
            preg_match('/\bPESA ?LINK\b/', $text) === 1 => Rail::PesaLink,
            preg_match('/\bRTGS\b/', $text) === 1 => Rail::Rtgs,
            preg_match('/\bEFT\b/', $text) === 1 => Rail::Eft,
            default => null,
        };
    }

    /**
     * @param  list<string>  $codes
     */
    private function balance(DOMElement $report, array $codes): ?int
    {
        foreach (Xml::all($report, 'Bal') as $balance) {
            $type = strtoupper(Xml::firstText($balance, 'Tp/CdOrPrtry/Cd', 'Tp/CdOrPrtry/Prtry') ?? '');

            if (! in_array($type, $codes, true)) {
                continue;
            }

            $amount = Xml::text($balance, 'Amt');

            if ($amount === null) {
                continue;
            }

            $minor = Amounts::toMinor($amount);

            return Direction::fromIso(Xml::text($balance, 'CdtDbtInd') ?? 'CRDT') === Direction::Debit ? -$minor : $minor;
        }

        return null;
    }

    private function day(?string $dateTime): ?string
    {
        return $dateTime !== null && preg_match('/^(\d{4}-\d{2}-\d{2})/', $dateTime, $match) === 1 ? $match[1] : null;
    }
}
