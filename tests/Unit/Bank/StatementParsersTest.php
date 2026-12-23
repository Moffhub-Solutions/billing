<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit\Bank;

use Moffhub\Billing\Bank\Statements\Data\StatementTransaction;
use Moffhub\Billing\Bank\Statements\Exceptions\StatementParseException;
use Moffhub\Billing\Bank\Statements\StatementReader;
use PHPUnit\Framework\TestCase;

class StatementParsersTest extends TestCase
{
    public const string MT940 = <<<'MT'
{1:F01KCBLKENXAXXX0000000000}{2:I940XXXXXXXXXXXXN}{4:
:20:STMT20261130
:25:1100223344
:28C:00245/001
:60F:C261129KES1000000,00
:61:2611301130C15000,00NTRFRCT-20261130-000001//FT26334ABC
:86:?20Cash deposit?32JOHN MWANGI
:61:2611301130D2500,50NCHGNONREF//CHG001
:86:Bank charges November
:61:2611301130RC500,00NTRFREV1//FT9
:86:Reversal
:62F:C261130KES1012000,00
-}
MT;

    public const string CAMT = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08">
  <BkToCstmrStmt>
    <GrpHdr><MsgId>MSG1</MsgId><CreDtTm>2026-12-01T06:00:00</CreDtTm></GrpHdr>
    <Stmt>
      <Id>STMT-20261130</Id>
      <FrToDt><FrDtTm>2026-11-30T00:00:00</FrDtTm><ToDtTm>2026-11-30T23:59:59</ToDtTm></FrToDt>
      <Acct><Id><Othr><Id>0110223344</Id></Othr></Id><Ccy>KES</Ccy></Acct>
      <Bal><Tp><CdOrPrtry><Cd>OPBD</Cd></CdOrPrtry></Tp><Amt Ccy="KES">5000.00</Amt><CdtDbtInd>CRDT</CdtDbtInd></Bal>
      <Bal><Tp><CdOrPrtry><Cd>CLBD</Cd></CdOrPrtry></Tp><Amt Ccy="KES">12500.00</Amt><CdtDbtInd>CRDT</CdtDbtInd></Bal>
      <Ntry>
        <Amt Ccy="KES">7500.00</Amt>
        <CdtDbtInd>CRDT</CdtDbtInd>
        <Sts><Cd>BOOK</Cd></Sts>
        <BookgDt><Dt>2026-11-30</Dt></BookgDt>
        <ValDt><Dt>2026-11-30</Dt></ValDt>
        <AcctSvcrRef>EQ123456</AcctSvcrRef>
        <NtryDtls><TxDtls>
          <Refs><EndToEndId>PAY-SBP-20261130-AB12CD</EndToEndId></Refs>
          <RltdPties><Dbtr><Pty><Nm>ACME TRADERS</Nm></Pty></Dbtr></RltdPties>
          <RmtInf><Ustrd>SBP permit payment</Ustrd></RmtInf>
        </TxDtls></NtryDtls>
      </Ntry>
    </Stmt>
  </BkToCstmrStmt>
</Document>
XML;

    public const string CSV = <<<'CSV'
Account Name,County Revenue Fund
Account Number,1100223344
Transaction Date,Value Date,Narrative,Reference,Money Out,Money In,Balance
30/11/2026,30/11/2026,CASH DEPOSIT BY J MWANGI,RCT-20261130-000002,,"1,200.00","10,200.00"
30/11/2026,30/11/2026,LEDGER FEE,,150.00,,"10,050.00"
,,Closing balance,,,,"10,050.00"
CSV;

    public function test_mt940_is_detected_and_read(): void
    {
        $reader = new StatementReader;
        $this->assertSame('mt940', $reader->detect(self::MT940));

        $statement = $reader->read(self::MT940)[0];

        $this->assertSame('1100223344', $statement->accountIdentifier);
        $this->assertSame('KES', $statement->currency);
        $this->assertSame('1000000.00', $statement->openingBalance);
        $this->assertCount(3, $statement->transactions);

        $deposit = $statement->transactions[0];
        $this->assertSame('15000.00', $deposit->amount);
        $this->assertTrue($deposit->isCredit());
        $this->assertSame('RCT-20261130-000001', $deposit->reference);
        $this->assertSame('FT26334ABC', $deposit->bankReference);
        $this->assertSame('JOHN MWANGI', $deposit->counterpartyName);
        $this->assertSame('2026-11-30', $deposit->valueDate->format('Y-m-d'));

        $charge = $statement->transactions[1];
        $this->assertSame(StatementTransaction::DEBIT, $charge->direction);
        $this->assertSame('2500.50', $charge->amount);
        $this->assertNull($charge->reference);

        $this->assertTrue($statement->transactions[2]->isReversal);
        $this->assertSame(StatementTransaction::DEBIT, $statement->transactions[2]->direction);
    }

    public function test_camt053_is_detected_and_read(): void
    {
        $reader = new StatementReader;
        $this->assertSame('camt053', $reader->detect(self::CAMT));

        $statement = $reader->read(self::CAMT)[0];

        $this->assertSame('0110223344', $statement->accountIdentifier);
        $this->assertSame('5000.00', $statement->openingBalance);
        $this->assertSame('12500.00', $statement->closingBalance);

        $entry = $statement->transactions[0];
        $this->assertSame('7500.00', $entry->amount);
        $this->assertSame('PAY-SBP-20261130-AB12CD', $entry->reference);
        $this->assertSame('EQ123456', $entry->bankReference);
        $this->assertSame('ACME TRADERS', $entry->counterpartyName);
        $this->assertSame('SBP permit payment', $entry->description);
    }

    public function test_camt053_refuses_a_doctype(): void
    {
        $this->expectException(StatementParseException::class);

        (new StatementReader)->read('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><Document><BkToCstmrStmt><Stmt>&e;</Stmt></BkToCstmrStmt></Document>', 'camt053');
    }

    public function test_csv_finds_the_header_below_account_details(): void
    {
        $statement = (new StatementReader)->read(self::CSV, 'csv')[0];

        $this->assertCount(2, $statement->transactions);
        $this->assertSame('1200.00', $statement->transactions[0]->amount);
        $this->assertTrue($statement->transactions[0]->isCredit());
        $this->assertSame('RCT-20261130-000002', $statement->transactions[0]->reference);
        $this->assertSame('150.00', $statement->transactions[1]->amount);
        $this->assertSame('1200.00', $statement->totalCredits());
    }

    public function test_csv_with_a_signed_amount_column(): void
    {
        $csv = "Date;Description;Amount\n2026-11-30;M-PESA C2B;2500\n2026-11-30;Charges;-30";
        $statement = (new StatementReader)->read($csv, 'csv')[0];

        $this->assertSame(StatementTransaction::CREDIT, $statement->transactions[0]->direction);
        $this->assertSame(StatementTransaction::DEBIT, $statement->transactions[1]->direction);
    }

    public function test_an_unknown_format_is_refused(): void
    {
        $this->expectException(StatementParseException::class);

        (new StatementReader)->read('hello world');
    }
}
