<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit\Bank;

use Moffhub\Billing\Bank\Banks\BankProfiles;
use Moffhub\Billing\Bank\Data\Direction;
use Moffhub\Billing\Bank\Data\Rail;
use Moffhub\Billing\Bank\Mt940\Mt940Parser;
use Moffhub\Billing\Bank\Support\Amounts;
use Moffhub\Billing\Bank\Support\References;
use PHPUnit\Framework\TestCase;

final class Mt940AndSupportTest extends TestCase
{
    public function test_an_mt940_statement_is_read_from_its_swift_envelope(): void
    {
        $statement = (new Mt940Parser)->parse((string) file_get_contents(__DIR__.'/../../Fixtures/Bank/statement.mt940'));

        $this->assertSame('mt940', $statement->format);
        $this->assertSame('STMT261201', $statement->statementId);
        $this->assertSame('1100223344', $statement->accountNumber);
        $this->assertSame('KES', $statement->currency);
        $this->assertSame('2026-11-30', $statement->fromDate);
        $this->assertSame('2026-12-01', $statement->toDate);
        $this->assertSame(100_000_000, $statement->openingBalance);
        $this->assertSame(105_225_050, $statement->closingBalance);

        [$pesalink, $cash, $charge] = $statement->entries;

        $this->assertSame(Direction::Credit, $pesalink->direction);
        $this->assertSame(1_250_050, $pesalink->amount);
        $this->assertSame('2026-12-01', $pesalink->bookingDate);
        $this->assertSame('FT26335AB12C', $pesalink->bankReference);
        $this->assertSame('LR-2026-0001', $pesalink->accountReference);
        $this->assertSame(Rail::PesaLink, $pesalink->rail);
        $this->assertSame('PESALINK INWARD JANE WANJIKU LAND RATES', $pesalink->narrative);

        $this->assertSame(4_000_000, $cash->amount);
        $this->assertNull($cash->accountReference);
        $this->assertSame('CHQ0098812', $cash->bankReference);
        $this->assertStringContainsString('SLIP 77812', (string) $cash->narrative);

        $this->assertSame(Direction::Debit, $charge->direction);
        $this->assertSame(25_000, $charge->amount);
    }

    public function test_a_pattern_finds_the_bill_in_the_mt940_narrative(): void
    {
        $statement = (new Mt940Parser('/SLIP (\d+)/'))->parse((string) file_get_contents(__DIR__.'/../../Fixtures/Bank/statement.mt940'));

        $this->assertSame('77812', $statement->entries[1]->accountReference);
    }

    public function test_reversals_and_year_end_entry_dates_are_read(): void
    {
        $statement = (new Mt940Parser)->parse(":20:X\n:25:1\n:60F:C261231KES0,\n:61:2612310102RD100,NTRFREF1//B1\n:86:RETURN\n:62F:D270102KES100,\n");
        $entry = $statement->entries[0];

        $this->assertTrue($entry->reversal);
        $this->assertSame(Direction::Debit, $entry->direction);
        $this->assertSame('2027-01-02', $entry->bookingDate);
        $this->assertSame('2026-12-31', $entry->valueDate);
        $this->assertSame(-10_000, $statement->closingBalance);
    }

    public function test_unreadable_mt940_is_refused(): void
    {
        foreach (['', ":20:X\n:61:garbage\n", ":25:1\n:62F:C261201KES1,00\n"] as $contents) {
            try {
                (new Mt940Parser)->parse($contents);
                $this->fail('Expected a refusal.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_amounts_never_pass_through_a_float(): void
    {
        $this->assertSame(125_050, Amounts::toMinor('1250.50'));
        $this->assertSame(125_050, Amounts::toMinor('1,250.50'));
        $this->assertSame(125_050, Amounts::toMinor('1250,5'));
        $this->assertSame(125_000, Amounts::toMinor('1250'));
        $this->assertSame(30, Amounts::toMinor('0.3'));
        $this->assertSame(99_999_999_999_999, Amounts::toMinor('999999999999.99'));
        $this->assertSame('0.30', Amounts::toDecimal(30));
        $this->assertSame('1250.05', Amounts::toDecimal(125_005));

        foreach (['', '12.345', '-5', '1e3', 'KES 10'] as $bad) {
            try {
                Amounts::toMinor($bad);
                $this->fail('Expected a refusal of '.$bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_references_round_trip_a_uuid_within_the_iso_limit(): void
    {
        $uuid = '0f8fad5b-d9cb-469f-a165-70867728950e';

        $this->assertSame('0F8FAD5BD9CB469FA16570867728950E', References::endToEnd($uuid));
        $this->assertSame($uuid, References::platformReference(References::endToEnd($uuid)));
        $this->assertLessThanOrEqual(35, strlen(References::messageId($uuid)));
        $this->assertSame(References::messageId($uuid), References::messageId($uuid));
        $this->assertSame('SETTLE-42', References::endToEnd('SETTLE-42'));
        $this->assertSame(32, strlen(References::endToEnd(str_repeat('x', 50))));
        $this->assertSame('NOT-HEX', References::platformReference('NOT-HEX'));
    }

    public function test_bank_names_resolve_to_clearing_codes(): void
    {
        $this->assertSame('01', BankProfiles::clearingCodeFor('KCB Bank'));
        $this->assertSame('68', BankProfiles::clearingCodeFor('Equity'));
        $this->assertSame('11', BankProfiles::clearingCodeFor('Co-op Bank'));
        $this->assertSame('07', BankProfiles::clearingCodeFor('ncba'));
        $this->assertSame('63', BankProfiles::clearingCodeFor('63'));
        $this->assertSame('01100', BankProfiles::clearingCodeFor('01100'));
        $this->assertNull(BankProfiles::clearingCodeFor('Bank of Nowhere'));

        foreach (BankProfiles::all() as $key => $profile) {
            $this->assertSame($key, $profile->key);
            $this->assertNotSame('', $profile->source);

            // Only the generic profile asserts nothing about a bank.
            $this->assertSame($key === BankProfiles::GENERIC, $profile->documented);
        }
    }
}
