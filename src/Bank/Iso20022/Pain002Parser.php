<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Iso20022;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use Moffhub\Billing\Bank\Data\TransferStatus;

/**
 * Reads an ISO 20022 customer payment status report (pain.002).
 *
 * A status can be given for the whole message (GrpSts), for a payment
 * information block (PmtInfSts) or per transaction (TxSts). The most specific
 * one wins: a transaction status over its block's, a block's over the group's.
 */
final class Pain002Parser
{
    public static function isPain002(DOMDocument $document): bool
    {
        return Xml::messageRoot($document)->localName === 'CstmrPmtStsRpt';
    }

    /**
     * @return list<TransferStatus>
     */
    public function parse(string $xml): array
    {
        return $this->parseDocument(Xml::load($xml));
    }

    /**
     * @return list<TransferStatus>
     */
    public function parseDocument(DOMDocument $document): array
    {
        $report = Xml::messageRoot($document);

        if ($report->localName !== 'CstmrPmtStsRpt') {
            throw new InvalidArgumentException('Not a pain.002 payment status report.');
        }

        $group = Xml::first($report, 'OrgnlGrpInfAndSts');

        if (! $group instanceof DOMElement) {
            throw new InvalidArgumentException('The pain.002 has no original group information.');
        }

        $messageId = Xml::text($group, 'OrgnlMsgId');

        if ($messageId === null) {
            throw new InvalidArgumentException('The pain.002 does not name the original message.');
        }

        $groupStatus = Xml::text($group, 'GrpSts');
        [$groupReasonCode, $groupReasonText] = $this->reason($group);

        $statuses = [];

        foreach (Xml::all($report, 'OrgnlPmtInfAndSts') as $block) {
            $blockId = Xml::text($block, 'OrgnlPmtInfId');
            $blockStatus = Xml::text($block, 'PmtInfSts') ?? $groupStatus;
            [$blockReasonCode, $blockReasonText] = $this->reason($block);

            $transactions = Xml::all($block, 'TxInfAndSts');

            foreach ($transactions as $transaction) {
                $code = Xml::text($transaction, 'TxSts') ?? $blockStatus;

                if ($code === null) {
                    continue;
                }

                [$reasonCode, $reasonText] = $this->reason($transaction);

                $statuses[] = new TransferStatus(
                    originalMessageId: $messageId,
                    originalPaymentInformationId: $blockId,
                    originalEndToEndId: Xml::text($transaction, 'OrgnlEndToEndId'),
                    isoCode: strtoupper($code),
                    reasonCode: $reasonCode ?? $blockReasonCode ?? $groupReasonCode,
                    reasonText: $reasonText ?? $blockReasonText ?? $groupReasonText,
                    bankReference: Xml::firstText($transaction, 'AcctSvcrRef', 'StsId'),
                );
            }

            if ($transactions === [] && $blockStatus !== null) {
                $statuses[] = new TransferStatus($messageId, $blockId, null, strtoupper($blockStatus), $blockReasonCode ?? $groupReasonCode, $blockReasonText ?? $groupReasonText);
            }
        }

        if ($statuses === [] && $groupStatus !== null) {
            $statuses[] = new TransferStatus($messageId, null, null, strtoupper($groupStatus), $groupReasonCode, $groupReasonText);
        }

        if ($statuses === []) {
            throw new InvalidArgumentException('The pain.002 carries no status.');
        }

        return $statuses;
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function reason(DOMElement $context): array
    {
        $reason = null;

        foreach ($context->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'StsRsnInf') {
                $reason = $child;

                break;
            }
        }

        if (! $reason instanceof DOMElement) {
            return [null, null];
        }

        return [
            Xml::firstText($reason, 'Rsn/Cd', 'Rsn/Prtry'),
            Xml::text($reason, 'AddtlInf'),
        ];
    }
}
