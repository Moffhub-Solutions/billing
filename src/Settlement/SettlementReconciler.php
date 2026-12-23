<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

use Moffhub\Billing\Contracts\SettlementLedger;

/**
 * Reconciles an aggregator settlement against the host's payments. The payer
 * pays the gross amount; the aggregator settles gross less a convenience fee
 * (eCitizen: KES 5 to 100, draft eCitizen Regulations 2026). Each line is
 * matched through the host's SettlementLedger; the fee becomes its own "fee"
 * line; anything that does not agree is flagged, never silently absorbed.
 * Persistence is the host's job: this returns a ReconciliationResult.
 *
 * Fee bounds default to config `billing.settlement.fee_min` / `fee_max`
 * (major units, 5 and 100).
 */
final class SettlementReconciler
{
    public function reconcile(
        SettlementFile $file,
        SettlementLedger $ledger,
        ?int $feeMin = null,
        ?int $feeMax = null,
        ?int $tolerance = null,
    ): ReconciliationResult {
        $feeMin ??= $this->configMinor('fee_min', 5);
        $feeMax ??= $this->configMinor('fee_max', 100);
        $tolerance ??= $this->configMinor('tolerance', 0);

        $lines = [];
        $gross = $fee = $net = 0;
        $differences = 0;
        $seen = [];

        foreach ($file->lines as $line) {
            [$status, $note, $payment] = $this->judge($line, $ledger, $seen, $tolerance);
            $key = $line->key();

            if ($key !== null) {
                $seen[$key] = true;
            }

            $feeStatus = $line->fee >= $feeMin && $line->fee <= $feeMax ? LineStatus::Matched : LineStatus::FeeOutOfRange;
            $lines[] = new ReconciledLine('payment', $line->paymentReference, $line->invoiceNumber, $line->clientInvoiceRef, $line->paidAt, $line->gross, $line->fee, $line->net, $payment?->id, $status, $note);

            if ($line->fee > 0) {
                $lines[] = new ReconciledLine('fee', $line->paymentReference, $line->invoiceNumber, $line->clientInvoiceRef, $line->paidAt, 0, $line->fee, -$line->fee, $payment?->id, $feeStatus, 'Convenience fee');
            }

            if ($status !== LineStatus::Matched || ($line->fee > 0 && $feeStatus !== LineStatus::Matched)) {
                $differences++;
            }

            $gross += $line->gross;
            $fee += $line->fee;
            $net += $line->net;
        }

        if ($file->declaredNet !== null && abs($file->declaredNet - $net) > 0) {
            $differences++;
        }

        return new ReconciliationResult($file->batchRef, $file->settlementDate, $gross, $fee, $net, $file->declaredNet, $differences, $lines);
    }

    /**
     * @param  array<string, bool>  $seen
     * @return array{0: LineStatus, 1: string|null, 2: MatchedPayment|null}
     */
    private function judge(SettlementLine $line, SettlementLedger $ledger, array $seen, int $tolerance): array
    {
        $key = $line->key();

        if ($key !== null && (isset($seen[$key]) || $ledger->alreadySettled($line->paymentReference, $line->invoiceNumber))) {
            return [LineStatus::Duplicate, 'Already settled in this or an earlier batch.', null];
        }

        $payment = $ledger->findPayment($line->paymentReference, $line->invoiceNumber);

        if (! $payment instanceof MatchedPayment) {
            return [LineStatus::Unmatched, 'No payment for this provider reference.', null];
        }

        if (abs($payment->amount - $line->gross) > $tolerance) {
            return [LineStatus::AmountMismatch, sprintf('Recorded %s, settlement says %s.', number_format($payment->amount / 100, 2), number_format($line->gross / 100, 2)), $payment];
        }

        if ($line->gross - $line->fee !== $line->net) {
            return [LineStatus::NetMismatch, 'Gross less fee does not equal the net paid.', $payment];
        }

        return [LineStatus::Matched, null, $payment];
    }

    private function configMinor(string $key, int $default): int
    {
        $value = config('billing.settlement.'.$key, $default);

        return (int) round((is_numeric($value) ? (float) $value : $default) * 100);
    }
}
