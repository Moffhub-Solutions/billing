<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

use Moffhub\Billing\Bank\Data\Direction;
use Moffhub\Billing\Bank\Data\StatementEntry;
use Moffhub\Billing\Bank\Support\Amounts;

/**
 * The ISO 20022 messages a bank sends, written the way a bank writes them.
 *
 * Used by the sandbox to answer as a bank would, by demos to produce a signed
 * credit notification for a bill, and by the tests. Never used to read a real
 * bank's message.
 */
final class SandboxMessages
{
    public static function statusReport(string $originalMessageId, string $paymentInformationId, string $endToEndId, string $status, ?string $reasonCode = null, ?string $reasonText = null, ?string $bankReference = null): string
    {
        $reason = $reasonCode === null ? '' : sprintf(
            '<StsRsnInf><Rsn><Cd>%s</Cd></Rsn>%s</StsRsnInf>',
            self::e($reasonCode),
            $reasonText === null ? '' : '<AddtlInf>'.self::e($reasonText).'</AddtlInf>',
        );

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.002.001.03"><CstmrPmtStsRpt>'
            .'<GrpHdr><MsgId>STS'.self::e(substr(hash('sha256', $originalMessageId.$status), 0, 20)).'</MsgId><CreDtTm>'.gmdate('Y-m-d\TH:i:s').'</CreDtTm></GrpHdr>'
            .'<OrgnlGrpInfAndSts><OrgnlMsgId>'.self::e($originalMessageId).'</OrgnlMsgId><OrgnlMsgNmId>pain.001.001.03</OrgnlMsgNmId></OrgnlGrpInfAndSts>'
            .'<OrgnlPmtInfAndSts><OrgnlPmtInfId>'.self::e($paymentInformationId).'</OrgnlPmtInfId>'
            .'<TxInfAndSts><OrgnlEndToEndId>'.self::e($endToEndId).'</OrgnlEndToEndId><TxSts>'.self::e($status).'</TxSts>'.$reason
            .($bankReference === null ? '' : '<AcctSvcrRef>'.self::e($bankReference).'</AcctSvcrRef>')
            .'</TxInfAndSts></OrgnlPmtInfAndSts>'
            .'</CstmrPmtStsRpt></Document>';
    }

    /**
     * A camt.054 for one movement on the account.
     */
    public static function notification(string $account, StatementEntry $entry): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.054.001.02"><BkToCstmrDbtCdtNtfctn>'
            .'<GrpHdr><MsgId>NTF'.self::e(substr(hash('sha256', $entry->bankReference), 0, 20)).'</MsgId><CreDtTm>'.gmdate('Y-m-d\TH:i:s').'</CreDtTm></GrpHdr>'
            .'<Ntfctn><Id>'.self::e($entry->bankReference).'</Id><CreDtTm>'.gmdate('Y-m-d\TH:i:s').'</CreDtTm>'
            .'<Acct><Id><Othr><Id>'.self::e($account).'</Id></Othr></Id><Ccy>'.self::e($entry->currency).'</Ccy></Acct>'
            .self::entry($entry)
            .'</Ntfctn></BkToCstmrDbtCdtNtfctn></Document>';
    }

    /**
     * A camt.053 end of day statement.
     *
     * @param  list<StatementEntry>  $entries
     */
    public static function statement(string $account, string $statementId, string $from, string $to, int $opening, array $entries, string $currency = 'KES'): string
    {
        $closing = $opening;

        foreach ($entries as $entry) {
            $closing += $entry->direction === Direction::Credit ? $entry->amount : -$entry->amount;
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt>'
            .'<GrpHdr><MsgId>STM'.self::e($statementId).'</MsgId><CreDtTm>'.gmdate('Y-m-d\TH:i:s').'</CreDtTm></GrpHdr>'
            .'<Stmt><Id>'.self::e($statementId).'</Id><CreDtTm>'.gmdate('Y-m-d\TH:i:s').'</CreDtTm>'
            .'<FrToDt><FrDtTm>'.self::e($from).'T00:00:00</FrDtTm><ToDtTm>'.self::e($to).'T23:59:59</ToDtTm></FrToDt>'
            .'<Acct><Id><Othr><Id>'.self::e($account).'</Id></Othr></Id><Ccy>'.self::e($currency).'</Ccy></Acct>'
            .self::balance('OPBD', $opening, $currency, $from)
            .self::balance('CLBD', $closing, $currency, $to)
            .implode('', array_map(self::entry(...), $entries))
            .'</Stmt></BkToCstmrStmt></Document>';
    }

    private static function balance(string $type, int $amount, string $currency, string $date): string
    {
        return '<Bal><Tp><CdOrPrtry><Cd>'.$type.'</Cd></CdOrPrtry></Tp>'
            .'<Amt Ccy="'.self::e($currency).'">'.Amounts::toDecimal(abs($amount)).'</Amt>'
            .'<CdtDbtInd>'.($amount < 0 ? 'DBIT' : 'CRDT').'</CdtDbtInd><Dt><Dt>'.self::e($date).'</Dt></Dt></Bal>';
    }

    private static function entry(StatementEntry $entry): string
    {
        $party = $entry->direction === Direction::Credit ? 'Dbtr' : 'Cdtr';
        $parties = '';

        if ($entry->counterpartyName !== null || $entry->counterpartyAccount !== null) {
            $parties = '<RltdPties>'
                .($entry->counterpartyName !== null ? "<{$party}><Nm>".self::e($entry->counterpartyName)."</Nm></{$party}>" : '')
                .($entry->counterpartyAccount !== null ? "<{$party}Acct><Id><Othr><Id>".self::e($entry->counterpartyAccount)."</Id></Othr></Id></{$party}Acct>" : '')
                .'</RltdPties>';
        }

        return '<Ntry>'
            .'<Amt Ccy="'.self::e($entry->currency).'">'.Amounts::toDecimal($entry->amount).'</Amt>'
            .'<CdtDbtInd>'.($entry->direction === Direction::Credit ? 'CRDT' : 'DBIT').'</CdtDbtInd>'
            .($entry->reversal ? '<RvslInd>true</RvslInd>' : '')
            .'<Sts>'.self::e($entry->status).'</Sts>'
            .'<BookgDt><Dt>'.self::e($entry->bookingDate).'</Dt></BookgDt>'
            .'<ValDt><Dt>'.self::e($entry->valueDate ?? $entry->bookingDate).'</Dt></ValDt>'
            .'<AcctSvcrRef>'.self::e($entry->bankReference).'</AcctSvcrRef>'
            .($entry->rail !== null ? '<BkTxCd><Prtry><Cd>'.self::e($entry->rail->localInstrument()).'</Cd></Prtry></BkTxCd>' : '')
            .'<NtryDtls><TxDtls>'
            .'<Refs><AcctSvcrRef>'.self::e($entry->bankReference).'</AcctSvcrRef><EndToEndId>'.self::e($entry->endToEndId ?? 'NOTPROVIDED').'</EndToEndId></Refs>'
            .$parties
            .($entry->accountReference !== null ? '<RmtInf><Ustrd>'.self::e($entry->accountReference).'</Ustrd></RmtInf>' : '')
            .($entry->narrative !== null ? '<AddtlTxInf>'.self::e($entry->narrative).'</AddtlTxInf>' : '')
            .'</TxDtls></NtryDtls>'
            .'</Ntry>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
