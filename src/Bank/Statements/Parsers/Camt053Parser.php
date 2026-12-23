<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Statements\Parsers;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Moffhub\Billing\Bank\Statements\Contracts\StatementParser;
use Moffhub\Billing\Bank\Statements\Data\Statement;
use Moffhub\Billing\Bank\Statements\Data\StatementTransaction;
use Moffhub\Billing\Bank\Statements\Exceptions\StatementParseException;

/**
 * ISO 20022 BankToCustomerStatement (camt.053.001.02 to .001.12).
 *
 * Queries use local-name() so every schema version reads the same way. The
 * XML is loaded with LIBXML_NONET and without entity substitution, so a
 * statement file cannot pull in external entities (XXE).
 */
final class Camt053Parser implements StatementParser
{
    public function format(): string
    {
        return 'camt053';
    }

    public function supports(string $contents): bool
    {
        return str_contains($contents, 'BkToCstmrStmt') || str_contains($contents, 'camt.053');
    }

    public function parse(string $contents): array
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($contents, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw StatementParseException::because('CAMT.053', 'the file is not well-formed XML.');
        }

        if ($dom->doctype !== null) {
            throw StatementParseException::because('CAMT.053', 'a DOCTYPE is not allowed in a statement.');
        }

        $xpath = new DOMXPath($dom);
        $statements = [];

        foreach ($this->nodes($xpath, "//*[local-name()='BkToCstmrStmt']/*[local-name()='Stmt']") as $stmt) {
            $statements[] = $this->statement($xpath, $stmt);
        }

        if ($statements === []) {
            throw StatementParseException::because('CAMT.053', 'no <Stmt> element found.');
        }

        return $statements;
    }

    private function statement(DOMXPath $xpath, DOMNode $stmt): Statement
    {
        $account = $this->text($xpath, "*[local-name()='Acct']/*[local-name()='Id']/*[local-name()='IBAN']", $stmt)
            ?? $this->text($xpath, "*[local-name()='Acct']/*[local-name()='Id']/*[local-name()='Othr']/*[local-name()='Id']", $stmt);

        $opening = null;
        $closing = null;
        $currency = $this->text($xpath, "*[local-name()='Acct']/*[local-name()='Ccy']", $stmt);

        foreach ($this->nodes($xpath, "*[local-name()='Bal']", $stmt) as $bal) {
            $code = $this->text($xpath, ".//*[local-name()='Cd']", $bal);
            $amountNode = $this->nodes($xpath, "*[local-name()='Amt']", $bal)[0] ?? null;
            [$amount] = Amount::parse($amountNode !== null ? $amountNode->textContent : '0');
            $sign = $this->text($xpath, "*[local-name()='CdtDbtInd']", $bal) === 'DBIT' ? '-' : '';

            if ($amountNode instanceof DOMElement) {
                $currency ??= $amountNode->getAttribute('Ccy') ?: null;
            }

            if (in_array($code, ['OPBD', 'PRCD'], true)) {
                $opening ??= $sign.$amount;
            }

            if (in_array($code, ['CLBD', 'CLAV'], true)) {
                $closing ??= $sign.$amount;
            }
        }

        $transactions = [];

        foreach ($this->nodes($xpath, "*[local-name()='Ntry']", $stmt) as $entry) {
            $transactions[] = $this->entry($xpath, $entry);
        }

        return new Statement(
            format: 'camt053',
            accountIdentifier: $account,
            transactions: $transactions,
            currency: $currency,
            statementId: $this->text($xpath, "*[local-name()='Id']", $stmt),
            openingBalance: $opening,
            closingBalance: $closing,
            periodFrom: $this->date($this->text($xpath, "*[local-name()='FrToDt']/*[local-name()='FrDtTm']", $stmt)),
            periodTo: $this->date($this->text($xpath, "*[local-name()='FrToDt']/*[local-name()='ToDtTm']", $stmt)),
        );
    }

    private function entry(DOMXPath $xpath, DOMNode $entry): StatementTransaction
    {
        [$amount] = Amount::parse($this->text($xpath, "*[local-name()='Amt']", $entry) ?? '0');
        $direction = $this->text($xpath, "*[local-name()='CdtDbtInd']", $entry) === 'DBIT'
            ? StatementTransaction::DEBIT
            : StatementTransaction::CREDIT;

        $booking = $this->date($this->text($xpath, "*[local-name()='BookgDt']/*", $entry));
        $value = $this->date($this->text($xpath, "*[local-name()='ValDt']/*", $entry)) ?? $booking;

        if ($value === null) {
            throw StatementParseException::because('CAMT.053', 'an entry has no booking or value date.');
        }

        $tx = "*[local-name()='NtryDtls']/*[local-name()='TxDtls']";
        $reference = $this->text($xpath, "{$tx}/*[local-name()='Refs']/*[local-name()='EndToEndId']", $entry);
        if ($reference === 'NOTPROVIDED') {
            $reference = null;
        }
        $reference ??= $this->text($xpath, "{$tx}/*[local-name()='RmtInf']/*[local-name()='Strd']/*[local-name()='CdtrRefInf']/*[local-name()='Ref']", $entry);

        $unstructured = [];
        foreach ($this->nodes($xpath, "{$tx}/*[local-name()='RmtInf']/*[local-name()='Ustrd']", $entry) as $node) {
            $unstructured[] = trim($node->textContent);
        }
        $additional = $this->text($xpath, "*[local-name()='AddtlNtryInf']", $entry);
        $description = trim(implode(' ', array_filter([...$unstructured, $additional])));

        // The paying party: Dbtr for a credit, Cdtr for a debit (v8+ nests a Pty element).
        $party = $direction === StatementTransaction::CREDIT ? 'Dbtr' : 'Cdtr';
        $partyAccount = $direction === StatementTransaction::CREDIT ? 'DbtrAcct' : 'CdtrAcct';
        $counterparty = $this->text($xpath, "{$tx}/*[local-name()='RltdPties']/*[local-name()='{$party}']/*[local-name()='Nm']", $entry)
            ?? $this->text($xpath, "{$tx}/*[local-name()='RltdPties']/*[local-name()='{$party}']/*[local-name()='Pty']/*[local-name()='Nm']", $entry);
        $counterpartyAccount = $this->text($xpath, "{$tx}/*[local-name()='RltdPties']/*[local-name()='{$partyAccount}']/*[local-name()='Id']//*[local-name()='IBAN' or local-name()='Id']", $entry);

        return new StatementTransaction(
            valueDate: $value,
            amount: $amount,
            direction: $direction,
            description: $description,
            reference: $reference,
            bankReference: $this->text($xpath, "*[local-name()='AcctSvcrRef']", $entry)
                ?? $this->text($xpath, "{$tx}/*[local-name()='Refs']/*[local-name()='AcctSvcrRef']", $entry),
            bookingDate: $booking,
            counterpartyName: $counterparty,
            counterpartyAccount: $counterpartyAccount,
            transactionCode: $this->text($xpath, "*[local-name()='BkTxCd']//*[local-name()='Cd']", $entry),
            isReversal: $this->text($xpath, "*[local-name()='RvslInd']", $entry) === 'true',
            raw: array_filter([
                'entry_ref' => $this->text($xpath, "*[local-name()='NtryRef']", $entry) ?? '',
                'status' => $this->text($xpath, "*[local-name()='Sts']", $entry)
                    ?? $this->text($xpath, "*[local-name()='Sts']/*[local-name()='Cd']", $entry) ?? '',
            ]),
        );
    }

    /** @return list<DOMNode> */
    private function nodes(DOMXPath $xpath, string $query, ?DOMNode $context = null): array
    {
        $result = $xpath->query($query, $context);

        if ($result === false) {
            return [];
        }

        $nodes = [];
        foreach ($result as $node) {
            if ($node instanceof DOMNode) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    private function text(DOMXPath $xpath, string $query, DOMNode $context): ?string
    {
        $node = $this->nodes($xpath, $query, $context)[0] ?? null;
        $value = $node !== null ? trim($node->textContent) : '';

        return $value !== '' ? $value : null;
    }

    private function date(?string $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));

        return $date === false ? null : $date;
    }
}
