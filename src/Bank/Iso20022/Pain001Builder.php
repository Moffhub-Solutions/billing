<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Iso20022;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use Moffhub\Billing\Bank\Data\Rail;
use Moffhub\Billing\Bank\Data\TransferInstruction;
use Moffhub\Billing\Bank\Support\Amounts;
use Moffhub\Billing\Bank\Support\Text;

/**
 * Builds an ISO 20022 customer credit transfer initiation (pain.001).
 *
 * One message, one payment information block, one transaction: a payout is
 * one transfer, and keeping it to one makes the bank's status report and
 * debit notification unambiguous. Element order follows the XSD, which banks
 * validate strictly.
 *
 * Two versions: pain.001.001.03 (the 2009 version most Kenyan host-to-host
 * channels still take) and pain.001.001.09 (the 2019 version, where the
 * requested execution date is wrapped in Dt and a BIC is BICFI).
 */
final class Pain001Builder
{
    public const string V03 = 'pain.001.001.03';

    public const string V09 = 'pain.001.001.09';

    public function __construct(
        private readonly string $version = self::V03,
        private readonly ?string $localInstrumentOverride = null,
    ) {
        if (! in_array($version, [self::V03, self::V09], true)) {
            throw new InvalidArgumentException('Unsupported pain.001 version: '.$version);
        }
    }

    public function build(
        TransferInstruction $transfer,
        string $debtorName,
        string $debtorAccount,
        ?string $debtorBankCode,
        ?string $debtorBic,
        ?DateTimeImmutable $createdAt = null,
    ): string {
        if ($transfer->amount <= 0) {
            throw new InvalidArgumentException('A credit transfer must be for more than zero.');
        }

        $createdAt ??= new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
        $amount = Amounts::toDecimal($transfer->amount);

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = false;

        $root = $document->createElementNS('urn:iso:std:iso:20022:tech:xsd:'.$this->version, 'Document');
        $document->appendChild($root);

        $initiation = $this->add($root, 'CstmrCdtTrfInitn');

        $header = $this->add($initiation, 'GrpHdr');
        $this->add($header, 'MsgId', $transfer->messageId);
        $this->add($header, 'CreDtTm', $createdAt->format('Y-m-d\TH:i:s'));
        $this->add($header, 'NbOfTxs', '1');
        $this->add($header, 'CtrlSum', $amount);
        $this->add($this->add($header, 'InitgPty'), 'Nm', Text::swift($debtorName, 140));

        $payment = $this->add($initiation, 'PmtInf');
        $this->add($payment, 'PmtInfId', $transfer->paymentInformationId);
        $this->add($payment, 'PmtMtd', 'TRF');
        $this->add($payment, 'BtchBookg', 'false');
        $this->add($payment, 'NbOfTxs', '1');
        $this->add($payment, 'CtrlSum', $amount);

        $type = $this->add($payment, 'PmtTpInf');
        $this->add($this->add($type, 'SvcLvl'), 'Cd', $transfer->rail->serviceLevel());
        $this->add($this->add($type, 'LclInstrm'), 'Prtry', $this->localInstrumentOverride ?? $transfer->rail->localInstrument());

        if ($this->version === self::V09) {
            $this->add($this->add($payment, 'ReqdExctnDt'), 'Dt', $transfer->executionDate);
        } else {
            $this->add($payment, 'ReqdExctnDt', $transfer->executionDate);
        }

        $this->add($this->add($payment, 'Dbtr'), 'Nm', Text::swift($debtorName, 140));
        $debtorAccountElement = $this->add($payment, 'DbtrAcct');
        $this->add($this->add($this->add($debtorAccountElement, 'Id'), 'Othr'), 'Id', $debtorAccount);
        $this->add($debtorAccountElement, 'Ccy', $transfer->currency);
        $this->agent($payment, 'DbtrAgt', $debtorBankCode, $debtorBic);
        $this->add($payment, 'ChrgBr', 'SLEV');

        $transaction = $this->add($payment, 'CdtTrfTxInf');
        $paymentId = $this->add($transaction, 'PmtId');
        $this->add($paymentId, 'InstrId', $transfer->endToEndId);
        $this->add($paymentId, 'EndToEndId', $transfer->endToEndId);

        $instructed = $this->add($this->add($transaction, 'Amt'), 'InstdAmt', $amount);
        $instructed->setAttribute('Ccy', $transfer->currency);

        // An internal transfer stays at the debtor's bank, so the creditor
        // agent is the debtor agent.
        $creditorBankCode = $transfer->rail === Rail::Internal ? ($transfer->creditorBankCode ?? $debtorBankCode) : $transfer->creditorBankCode;
        $creditorBic = $transfer->rail === Rail::Internal ? ($transfer->creditorBic ?? $debtorBic) : $transfer->creditorBic;
        // A PesaLink payment to a phone number has no creditor bank to name:
        // PesaLink finds the account the number is registered to.
        if (! $transfer->creditorIsPhone || $creditorBankCode !== null || $creditorBic !== null) {
            $this->agent($transaction, 'CdtrAgt', $creditorBankCode, $creditorBic);
        }

        $this->add($this->add($transaction, 'Cdtr'), 'Nm', Text::swift($transfer->creditorName, 140));
        $creditorOther = $this->add($this->add($this->add($transaction, 'CdtrAcct'), 'Id'), 'Othr');
        $this->add($creditorOther, 'Id', $transfer->creditorAccount);

        if ($transfer->creditorIsPhone) {
            // PesaLink can address a phone number registered to an account.
            $this->add($this->add($creditorOther, 'SchmeNm'), 'Prtry', 'MSISDN');
        }

        $this->add($this->add($transaction, 'RmtInf'), 'Ustrd', Text::swift($transfer->remittance, 140));

        $xml = $document->saveXML();

        if ($xml === false) {
            throw new InvalidArgumentException('The pain.001 message could not be serialised.');
        }

        return $xml;
    }

    private function agent(DOMElement $parent, string $name, ?string $bankCode, ?string $bic): void
    {
        $institution = $this->add($this->add($parent, $name), 'FinInstnId');

        if ($bic !== null && $bic !== '') {
            $this->add($institution, $this->version === self::V09 ? 'BICFI' : 'BIC', $bic);

            return;
        }

        if ($bankCode !== null && $bankCode !== '') {
            $this->add($this->add($institution, 'ClrSysMmbId'), 'MmbId', $bankCode);

            return;
        }

        throw new InvalidArgumentException('A bank agent needs a BIC or a clearing code ('.$name.').');
    }

    private function add(DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        $document = $parent->ownerDocument;

        if (! $document instanceof DOMDocument) {
            throw new InvalidArgumentException('Detached XML element.');
        }

        $element = $document->createElementNS('urn:iso:std:iso:20022:tech:xsd:'.$this->version, $name);

        if ($value !== null) {
            $element->appendChild($document->createTextNode($value));
        }

        $parent->appendChild($element);

        return $element;
    }
}
