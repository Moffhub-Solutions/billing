<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

use InvalidArgumentException;
use Moffhub\Billing\Bank\Contracts\BankTransport;
use Moffhub\Billing\Bank\Iso20022\Xml;
use Moffhub\Billing\Bank\Support\Amounts;

/**
 * A bank that lives in the process, for demos and tests. No network, no money.
 *
 * It answers a pain.001 with a pain.002 at once, chosen by the amount's cents
 * so a demo can show every outcome:
 *
 * | Cents | Answer |
 * |---|---|
 * | 99 | RJCT, reason AC04 (closed account) |
 * | 13 | ACSP, accepted and still settling (the final status would follow as a webhook) |
 * | anything else | ACSC, settled |
 *
 * A statement request answers with a camt.053 for the dates asked, with
 * opening and closing balances and no movements: the sandbox keeps no account
 * history between requests. Movements are simulated by posting signed
 * notifications built with SandboxMessages (see docs/BANK_HOST_TO_HOST.md).
 */
final class SandboxBank implements BankTransport
{
    public const string REJECT_CENTS = '99';

    public const string PENDING_CENTS = '13';

    public function __construct(
        private readonly string $account,
    ) {}

    public function send(string $method, string $path, string $body, array $headers = [], array $query = []): TransportResponse
    {
        if ($method === 'POST' && str_ends_with($path, '/payments')) {
            return $this->payment($body);
        }

        if ($method === 'GET' && str_ends_with($path, '/statements')) {
            $from = $query['from'] ?? gmdate('Y-m-d');
            $to = $query['to'] ?? $from;

            return new TransportResponse(200, SandboxMessages::statement($this->account, 'SBX'.str_replace('-', '', $from), $from, $to, 0, []), ['content-type' => 'application/xml']);
        }

        if ($method === 'GET' && str_ends_with($path, '/health')) {
            return new TransportResponse(200, 'ok');
        }

        return new TransportResponse(404, 'Not found');
    }

    private function payment(string $body): TransportResponse
    {
        try {
            $document = Xml::load($body);
        } catch (InvalidArgumentException) {
            return new TransportResponse(400, 'Not XML');
        }

        $messageId = Xml::text($document->documentElement ?? $document, 'CstmrCdtTrfInitn/GrpHdr/MsgId');
        $block = Xml::first($document->documentElement ?? $document, 'CstmrCdtTrfInitn/PmtInf');

        if ($messageId === null || $block === null) {
            return new TransportResponse(400, 'Not a pain.001');
        }

        $paymentInformationId = Xml::text($block, 'PmtInfId') ?? '';
        $endToEndId = Xml::text($block, 'CdtTrfTxInf/PmtId/EndToEndId') ?? '';
        $amount = Amounts::toMinor(Xml::text($block, 'CdtTrfTxInf/Amt/InstdAmt') ?? '0');
        $cents = str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
        $reference = 'SBX'.strtoupper(substr(hash('sha256', $messageId), 0, 12));

        $report = match ($cents) {
            self::REJECT_CENTS => SandboxMessages::statusReport($messageId, $paymentInformationId, $endToEndId, 'RJCT', 'AC04', 'Closed account number (sandbox)', $reference),
            self::PENDING_CENTS => SandboxMessages::statusReport($messageId, $paymentInformationId, $endToEndId, 'ACSP', null, null, $reference),
            default => SandboxMessages::statusReport($messageId, $paymentInformationId, $endToEndId, 'ACSC', null, null, $reference),
        };

        return new TransportResponse(200, $report, ['content-type' => 'application/xml']);
    }
}
