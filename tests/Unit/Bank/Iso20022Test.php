<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit\Bank;

use DateTimeImmutable;
use Moffhub\Billing\Bank\Data\Direction;
use Moffhub\Billing\Bank\Data\Rail;
use Moffhub\Billing\Bank\Data\TransferInstruction;
use Moffhub\Billing\Bank\Iso20022\CamtParser;
use Moffhub\Billing\Bank\Iso20022\Pain001Builder;
use Moffhub\Billing\Bank\Iso20022\Pain002Parser;
use Moffhub\Billing\Bank\Iso20022\Xml;
use PHPUnit\Framework\TestCase;

final class Iso20022Test extends TestCase
{
    private function transfer(Rail $rail = Rail::Rtgs, int $amount = 150_000_050, bool $phone = false): TransferInstruction
    {
        return new TransferInstruction(
            messageId: 'PO0F8FAD5BD9CB469FA16570867728950E',
            paymentInformationId: '0F8FAD5BD9CB469FA16570867728950E',
            endToEndId: '0F8FAD5BD9CB469FA16570867728950E',
            amount: $amount,
            currency: 'KES',
            rail: $rail,
            creditorName: 'Trans Nzoia County <Treasury> & Co',
            creditorAccount: $phone ? '254712345678' : '1234567890',
            creditorBankCode: $phone ? null : '01',
            creditorBic: null,
            remittance: 'Settlement batch 0f8fad5b',
            executionDate: '2026-12-01',
            creditorIsPhone: $phone,
        );
    }

    /**
     * @return list<string>
     */
    private function childNames(\DOMElement $element): array
    {
        $names = [];

        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $names[] = (string) $child->localName;
            }
        }

        return $names;
    }

    public function test_pain001_version03_follows_the_schema_order(): void
    {
        $xml = (new Pain001Builder)->build($this->transfer(), 'Trans Nzoia County', '1100223344', '68', null, new DateTimeImmutable('2026-12-01T09:30:00'));
        $document = Xml::load($xml);
        $root = $document->documentElement;
        $this->assertInstanceOf(\DOMElement::class, $root);

        $this->assertSame('urn:iso:std:iso:20022:tech:xsd:pain.001.001.03', $root->namespaceURI);
        $this->assertSame('2026-12-01T09:30:00', Xml::text($root, 'CstmrCdtTrfInitn/GrpHdr/CreDtTm'));
        $this->assertSame('1', Xml::text($root, 'CstmrCdtTrfInitn/GrpHdr/NbOfTxs'));
        $this->assertSame('1500000.50', Xml::text($root, 'CstmrCdtTrfInitn/GrpHdr/CtrlSum'));

        $block = Xml::first($root, 'CstmrCdtTrfInitn/PmtInf');
        $this->assertInstanceOf(\DOMElement::class, $block);
        $this->assertSame(['PmtInfId', 'PmtMtd', 'BtchBookg', 'NbOfTxs', 'CtrlSum', 'PmtTpInf', 'ReqdExctnDt', 'Dbtr', 'DbtrAcct', 'DbtrAgt', 'ChrgBr', 'CdtTrfTxInf'], $this->childNames($block));
        $this->assertSame('2026-12-01', Xml::text($block, 'ReqdExctnDt'));
        $this->assertSame('URGP', Xml::text($block, 'PmtTpInf/SvcLvl/Cd'));

        $transaction = Xml::first($block, 'CdtTrfTxInf');
        $this->assertInstanceOf(\DOMElement::class, $transaction);
        $this->assertSame(['PmtId', 'Amt', 'CdtrAgt', 'Cdtr', 'CdtrAcct', 'RmtInf'], $this->childNames($transaction));
        $this->assertSame('KES', Xml::first($transaction, 'Amt/InstdAmt')?->getAttribute('Ccy'));
        $this->assertSame('0F8FAD5BD9CB469FA16570867728950E', Xml::text($transaction, 'PmtId/EndToEndId'));
        // Only the SWIFT character set survives.
        $this->assertSame('Trans Nzoia County Treasury Co', Xml::text($transaction, 'Cdtr/Nm'));
    }

    public function test_pain001_version09_wraps_the_date_and_uses_bicfi(): void
    {
        $xml = (new Pain001Builder(Pain001Builder::V09))->build($this->transfer(Rail::Eft, 1_000), 'County', '1100223344', null, 'EQBLKENA');
        $root = Xml::load($xml)->documentElement;
        $this->assertInstanceOf(\DOMElement::class, $root);

        $this->assertSame('urn:iso:std:iso:20022:tech:xsd:pain.001.001.09', $root->namespaceURI);
        $this->assertSame('2026-12-01', Xml::text($root, 'CstmrCdtTrfInitn/PmtInf/ReqdExctnDt/Dt'));
        $this->assertSame('EQBLKENA', Xml::text($root, 'CstmrCdtTrfInitn/PmtInf/DbtrAgt/FinInstnId/BICFI'));
        $this->assertSame('NURG', Xml::text($root, 'CstmrCdtTrfInitn/PmtInf/PmtTpInf/SvcLvl/Cd'));
        $this->assertSame('10.00', Xml::text($root, 'CstmrCdtTrfInitn/PmtInf/CdtTrfTxInf/Amt/InstdAmt'));
    }

    public function test_a_pesa_link_payment_to_a_phone_names_the_number_and_no_bank(): void
    {
        $root = Xml::load((new Pain001Builder)->build($this->transfer(Rail::PesaLink, 50_000, true), 'County', '1100223344', '68', null))->documentElement;
        $this->assertInstanceOf(\DOMElement::class, $root);

        $this->assertSame('PESALINK', Xml::text($root, 'CstmrCdtTrfInitn/PmtInf/PmtTpInf/LclInstrm/Prtry'));
        $this->assertSame('MSISDN', Xml::text($root, 'CstmrCdtTrfInitn/PmtInf/CdtTrfTxInf/CdtrAcct/Id/Othr/SchmeNm/Prtry'));
        $this->assertNull(Xml::first($root, 'CstmrCdtTrfInitn/PmtInf/CdtTrfTxInf/CdtrAgt'));
    }

    public function test_an_internal_transfer_uses_the_debtor_bank_and_a_nought_transfer_is_refused(): void
    {
        $internal = $this->transfer(Rail::Internal);
        $root = Xml::load((new Pain001Builder)->build(new TransferInstruction('M', 'P', 'E', 100, 'KES', Rail::Internal, 'X', '1', null, null, 'r', '2026-12-01'), 'County', '1', '68', null))->documentElement;
        $this->assertInstanceOf(\DOMElement::class, $root);
        $this->assertSame('68', Xml::text($root, 'CstmrCdtTrfInitn/PmtInf/CdtTrfTxInf/CdtrAgt/FinInstnId/ClrSysMmbId/MmbId'));
        $this->assertSame(Rail::Internal, $internal->rail);

        $this->expectException(\InvalidArgumentException::class);
        (new Pain001Builder)->build($this->transfer(Rail::Eft, 0), 'County', '1', '68', null);
    }

    public function test_pain002_takes_the_most_specific_status(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.002.001.10">
              <CstmrPmtStsRpt>
                <GrpHdr><MsgId>R1</MsgId><CreDtTm>2026-12-01T10:00:00</CreDtTm></GrpHdr>
                <OrgnlGrpInfAndSts><OrgnlMsgId>PO1</OrgnlMsgId><OrgnlMsgNmId>pain.001.001.09</OrgnlMsgNmId><GrpSts>PART</GrpSts></OrgnlGrpInfAndSts>
                <OrgnlPmtInfAndSts>
                  <OrgnlPmtInfId>B1</OrgnlPmtInfId>
                  <PmtInfSts>ACSP</PmtInfSts>
                  <TxInfAndSts><OrgnlEndToEndId>E1</OrgnlEndToEndId><TxSts>ACCC</TxSts><AcctSvcrRef>FT1</AcctSvcrRef></TxInfAndSts>
                  <TxInfAndSts><OrgnlEndToEndId>E2</OrgnlEndToEndId><TxSts>RJCT</TxSts><StsRsnInf><Rsn><Prtry>NARR</Prtry></Rsn><AddtlInf>Name mismatch</AddtlInf></StsRsnInf></TxInfAndSts>
                  <TxInfAndSts><OrgnlEndToEndId>E3</OrgnlEndToEndId></TxInfAndSts>
                </OrgnlPmtInfAndSts>
              </CstmrPmtStsRpt>
            </Document>
            XML;

        $statuses = (new Pain002Parser)->parse($xml);

        $this->assertCount(3, $statuses);
        $this->assertSame(['completed', 'failed', 'pending'], array_map(static fn ($s): string => $s->outcome(), $statuses));
        $this->assertSame('FT1', $statuses[0]->bankReference);
        $this->assertSame('Rejected by the bank: NARR Name mismatch', $statuses[1]->failureReason());
        $this->assertSame('ACSP', $statuses[2]->isoCode);
        $this->assertSame('PO1', $statuses[2]->originalMessageId);
    }

    public function test_a_group_only_rejection_is_still_a_status(): void
    {
        $xml = '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.002.001.03"><CstmrPmtStsRpt><GrpHdr><MsgId>R</MsgId></GrpHdr>'
            .'<OrgnlGrpInfAndSts><OrgnlMsgId>PO9</OrgnlMsgId><GrpSts>RJCT</GrpSts><StsRsnInf><Rsn><Cd>FF01</Cd></Rsn></StsRsnInf></OrgnlGrpInfAndSts></CstmrPmtStsRpt></Document>';

        $statuses = (new Pain002Parser)->parse($xml);

        $this->assertCount(1, $statuses);
        $this->assertSame('failed', $statuses[0]->outcome());
        $this->assertSame('FF01', $statuses[0]->reasonCode);
    }

    public function test_camt053_is_read_with_balances_batch_split_and_references(): void
    {
        $statement = (new CamtParser)->parse((string) file_get_contents(__DIR__.'/../../Fixtures/Bank/camt053.xml'));

        $this->assertSame('camt.053', $statement->format);
        $this->assertSame('20261201-1100223344', $statement->statementId);
        $this->assertSame('1100223344', $statement->accountNumber);
        $this->assertSame('2026-12-01', $statement->fromDate);
        $this->assertSame(100_000_000, $statement->openingBalance);
        $this->assertSame(126_325_050, $statement->closingBalance);
        $this->assertCount(4, $statement->entries);
        $this->assertCount(3, $statement->credits());

        [$citizen, $bulkA, $bulkB, $charge] = $statement->entries;

        $this->assertSame(1_250_050, $citizen->amount);
        $this->assertSame('FT26335AB12C', $citizen->bankReference);
        $this->assertNull($citizen->endToEndId);
        $this->assertSame('LR20260001', $citizen->accountReference);
        $this->assertSame('JANE WANJIKU', $citizen->counterpartyName);
        $this->assertSame('0712345678901', $citizen->counterpartyAccount);
        $this->assertSame(Rail::PesaLink, $citizen->rail);

        $this->assertSame(10_000_000, $bulkA->amount);
        $this->assertSame('BULK2633500017-A', $bulkA->bankReference);
        $this->assertSame('SBP-2026-0442', $bulkA->accountReference);
        $this->assertStringContainsString('PAYSTACK SETTLEMENT', (string) $bulkA->narrative);
        $this->assertSame(15_000_000, $bulkB->amount);

        $this->assertSame(Direction::Debit, $charge->direction);
        $this->assertSame(25_000, $charge->amount);
        $this->assertSame('CHG2633599', $charge->bankReference);
        $this->assertSame(Rail::Rtgs, $charge->rail);
    }

    public function test_a_reference_pattern_limits_the_bill_reference_to_what_matches(): void
    {
        $statement = (new CamtParser('/\bSBP-\d{4}-\d{4}\b/'))->parse((string) file_get_contents(__DIR__.'/../../Fixtures/Bank/camt053.xml'));

        $this->assertNull($statement->entries[0]->accountReference);
        $this->assertSame('SBP-2026-0442', $statement->entries[1]->accountReference);
    }

    public function test_hostile_or_foreign_xml_is_refused(): void
    {
        foreach ([
            '',
            'not xml',
            '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file:///etc/passwd">]><d>&x;</d>',
            '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.052.001.02"><BkToCstmrAcctRpt/></Document>',
            '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><GrpHdr/></BkToCstmrStmt></Document>',
        ] as $xml) {
            try {
                (new CamtParser)->parse($xml);
                $this->fail('Expected a refusal.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_camt054_version08_status_and_party_wrappers_are_read(): void
    {
        $xml = '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.054.001.08"><BkToCstmrDbtCdtNtfctn><GrpHdr><MsgId>N1</MsgId></GrpHdr>'
            .'<Ntfctn><Id>N1</Id><Acct><Id><Othr><Id>1100223344</Id></Othr></Id></Acct>'
            .'<Ntry><Amt Ccy="KES">1,500.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><Sts><Cd>PDNG</Cd></Sts><BookgDt><DtTm>2026-12-01T08:15:00+03:00</DtTm></BookgDt>'
            .'<NtryDtls><TxDtls><Refs><AcctSvcrRef>FT9</AcctSvcrRef><EndToEndId>SLIP-77812</EndToEndId></Refs><RltdPties><Dbtr><Pty><Nm>ACME LTD</Nm></Pty></Dbtr></RltdPties></TxDtls></NtryDtls>'
            .'</Ntry></Ntfctn></BkToCstmrDbtCdtNtfctn></Document>';

        $statement = (new CamtParser)->parse($xml);
        $entry = $statement->entries[0];

        $this->assertSame('camt.054', $statement->format);
        $this->assertSame(150_000, $entry->amount);
        $this->assertSame('PDNG', $entry->status);
        $this->assertSame('2026-12-01', $entry->bookingDate);
        $this->assertSame('ACME LTD', $entry->counterpartyName);
        $this->assertSame('SLIP-77812', $entry->accountReference);
        $this->assertSame('SLIP-77812', $entry->endToEndId);
    }
}
