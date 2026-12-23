<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Unit;

use Moffhub\Billing\Contracts\SettlementLedger;
use Moffhub\Billing\Settlement\LineStatus;
use Moffhub\Billing\Settlement\MatchedPayment;
use Moffhub\Billing\Settlement\SettlementException;
use Moffhub\Billing\Settlement\SettlementParser;
use Moffhub\Billing\Settlement\SettlementReconciler;
use Moffhub\Billing\Tests\BaseTestCase;

class SettlementReconciliationTest extends BaseTestCase
{
    public function test_it_parses_a_csv_settlement_into_minor_units(): void
    {
        $csv = "payment_reference,invoice_number,gross_amount,convenience_fee,net_amount,settlement_batch,settlement_date\nPF1,INV1,\"1,000.00\",10,990,B-1,2026-12-02\nPF2,INV2,500,5,,B-1,2026-12-02";

        $file = SettlementParser::parse($csv);

        $this->assertSame('B-1', $file->batchRef);
        $this->assertSame('2026-12-02', $file->settlementDate);
        $this->assertCount(2, $file->lines);
        $this->assertSame(100000, $file->lines[0]->gross);
        $this->assertSame(1000, $file->lines[0]->fee);
        $this->assertSame(49500, $file->lines[1]->net, 'net defaults to gross less fee');
    }

    public function test_it_parses_json_with_a_declared_net(): void
    {
        $file = SettlementParser::parse(json_encode(['batch_ref' => 'J-1', 'net_total' => 495.0, 'lines' => [
            ['payment_reference' => 'PF1', 'gross_amount' => 500, 'convenience_fee' => 5, 'net_amount' => 495],
        ]], JSON_THROW_ON_ERROR));

        $this->assertSame(49500, $file->declaredNet);
        $this->assertSame('J-1', $file->batchRef);
    }

    public function test_unreadable_files_are_refused(): void
    {
        foreach (['', '{"lines": 5}', "foo,bar\n1,2", "gross_amount\n"] as $content) {
            try {
                SettlementParser::parse($content, 'X');
                $this->fail('Expected a SettlementException for: '.$content);
            } catch (SettlementException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_clean_batch_reconciles_and_posts_the_fee_as_its_own_line(): void
    {
        $file = SettlementParser::parse("payment_reference,gross_amount,convenience_fee,net_amount,settlement_batch\nPF1,500,5,495,B-1\nPF2,1000,10,990,B-1");
        $result = (new SettlementReconciler)->reconcile($file, $this->ledger(['PF1' => 50000, 'PF2' => 100000]));

        $this->assertTrue($result->reconciled());
        $this->assertSame(150000, $result->gross);
        $this->assertSame(1500, $result->fee);
        $this->assertSame(148500, $result->net);
        $this->assertCount(2, $result->feeLines());
        $this->assertSame(-500, $result->feeLines()[0]->net);
        $this->assertSame('reconciled', $result->toArray()['status']);
    }

    public function test_every_difference_is_flagged(): void
    {
        $csv = "payment_reference,gross_amount,convenience_fee,net_amount,settlement_batch\n"
            ."UNK,500,5,495,B-2\n"
            ."AMT,500,5,495,B-2\n"
            ."NET,500,5,400,B-2\n"
            ."FEE,500,250,250,B-2\n"
            ."AMT,500,5,495,B-2\n"
            .'OLD,500,5,495,B-2';
        $ledger = $this->ledger(['AMT' => 60000, 'NET' => 50000, 'FEE' => 50000, 'OLD' => 50000], ['OLD']);

        $result = (new SettlementReconciler)->reconcile(SettlementParser::parse($csv), $ledger);

        $byStatus = [];
        foreach ($result->lines as $line) {
            if ($line->kind === 'payment') {
                $byStatus[$line->paymentReference.'#'.count($byStatus)] = $line->status;
            }
        }

        $this->assertSame([
            LineStatus::Unmatched, LineStatus::AmountMismatch, LineStatus::NetMismatch,
            LineStatus::Matched, LineStatus::Duplicate, LineStatus::Duplicate,
        ], array_values($byStatus));
        $fee = array_values(array_filter($result->lines, static fn ($l): bool => $l->kind === 'fee' && $l->paymentReference === 'FEE'))[0];
        $this->assertSame(LineStatus::FeeOutOfRange, $fee->status);
        $this->assertFalse($result->reconciled());
        $this->assertSame(6, $result->differenceCount);
    }

    public function test_a_declared_net_that_disagrees_counts_as_a_difference(): void
    {
        $file = SettlementParser::parse(json_encode(['batch_ref' => 'B-3', 'net_total' => 500.0, 'lines' => [
            ['payment_reference' => 'PF1', 'gross_amount' => 500, 'convenience_fee' => 5, 'net_amount' => 495],
        ]], JSON_THROW_ON_ERROR));

        $result = (new SettlementReconciler)->reconcile($file, $this->ledger(['PF1' => 50000]));

        $this->assertSame(1, $result->differenceCount);
        $this->assertSame(500, $result->declaredNetDifference());
    }

    public function test_fee_bounds_come_from_config(): void
    {
        config()->set('billing.settlement.fee_max', 3);
        $file = SettlementParser::parse("payment_reference,gross_amount,convenience_fee,net_amount,settlement_batch\nPF1,500,5,495,B-4");

        $result = (new SettlementReconciler)->reconcile($file, $this->ledger(['PF1' => 50000]));

        $this->assertSame(LineStatus::FeeOutOfRange, $result->feeLines()[0]->status);
    }

    /**
     * @param  array<string, int>  $payments
     * @param  list<string>  $settled
     */
    private function ledger(array $payments, array $settled = []): SettlementLedger
    {
        return new class($payments, $settled) implements SettlementLedger
        {
            /**
             * @param  array<string, int>  $payments
             * @param  list<string>  $settled
             */
            public function __construct(private array $payments, private array $settled) {}

            public function findPayment(?string $paymentReference, ?string $invoiceNumber): ?MatchedPayment
            {
                $key = (string) $paymentReference;

                return isset($this->payments[$key]) ? new MatchedPayment($key, $this->payments[$key]) : null;
            }

            public function alreadySettled(?string $paymentReference, ?string $invoiceNumber): bool
            {
                return in_array($paymentReference, $this->settled, true);
            }
        };
    }
}
