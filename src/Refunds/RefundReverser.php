<?php

declare(strict_types=1);

namespace Moffhub\Billing\Refunds;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moffhub\Billing\Contracts\PeriodGuard;
use Moffhub\Billing\Enums\PaymentStatus;
use Moffhub\Billing\Events\PaymentRefundReversed;
use Moffhub\Billing\Exceptions\PeriodClosedException;
use Moffhub\Billing\Models\Payment;

/**
 * Reverses a refunded package Payment as a negative entry (the original is
 * never edited except for metadata and the refunded status). Idempotent on the
 * cumulative refunded total. Host concerns (bill balance, department split,
 * receipts, notifying the payer) belong in a listener for PaymentRefundReversed.
 */
final class RefundReverser
{
    public function __construct(private readonly PeriodGuard $periods) {}

    /** @param int|null $refundedTotal cumulative amount refunded in minor units; null means the whole payment */
    public function reverse(Payment $payment, ?int $refundedTotal = null, string $reason = 'Refunded at the gateway'): ReversalResult
    {
        if ($payment->amount <= 0 || $payment->status === PaymentStatus::FAILED || $payment->status === PaymentStatus::PENDING) {
            return new ReversalResult(ReversalResult::NOT_REVERSIBLE, 0, null);
        }

        $now = now();

        if (! $this->periods->isOpen($now)) {
            throw new PeriodClosedException('The accounting period is closed; the refund reversal cannot be posted today.');
        }

        /** @var array{0: ReversalResult, 1: PaymentRefundReversed|null} $outcome */
        $outcome = DB::transaction(function () use ($payment, $refundedTotal, $reason, $now): array {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $plan = RefundReversal::plan($locked->amount, $refundedTotal, $this->alreadyReversed($locked));

            if ($plan->isNoop()) {
                return [new ReversalResult(ReversalResult::ALREADY_REVERSED, 0, null), null];
            }

            $original = $locked->paid_at ?? $locked->created_at;
            $adjustment = ! $this->periods->isOpen($original);

            $reversal = new Payment;
            $reversal->ulid = Str::ulid()->toBase32();
            $reversal->billable_type = $locked->billable_type;
            $reversal->billable_id = $locked->billable_id;
            $reversal->subscription_id = $locked->subscription_id;
            $reversal->invoice_id = $locked->invoice_id;
            $reversal->amount = -$plan->delta;
            $reversal->currency = $locked->currency;
            $reversal->status = PaymentStatus::REFUNDED;
            $reversal->payment_provider = $locked->payment_provider;
            $reversal->payment_method = $locked->payment_method;
            $reversal->paid_at = $now;
            $reversal->metadata = array_filter([
                'reverses_payment' => $locked->ulid,
                'reversal_kind' => 'refund',
                'reversal_reason' => $reason,
                'original_provider_payment_id' => $locked->provider_payment_id,
                'adjustment_entry' => $adjustment ? true : null,
                'refund_total_after' => $plan->target,
            ], static fn (mixed $v): bool => $v !== null);
            $reversal->save();

            $metadata = $locked->metadata ?? [];
            $metadata['refunded_amount'] = $plan->target;
            $metadata['refunded_at'] = $now->toIso8601String();

            if ($plan->full) {
                $metadata['reversed_by_payment'] = $reversal->ulid;
                $locked->status = PaymentStatus::REFUNDED;
                $locked->refunded_at = $now;
            }

            $locked->metadata = $metadata;
            $locked->save();

            return [
                new ReversalResult(ReversalResult::REVERSED, $plan->delta, $reversal),
                new PaymentRefundReversed($locked, $reversal, $plan->delta, $plan->full, $reason, $adjustment),
            ];
        });

        [$result, $event] = $outcome;

        if ($event instanceof PaymentRefundReversed) {
            event($event);
        }

        return $result;
    }

    private function alreadyReversed(Payment $payment): int
    {
        return abs((int) Payment::query()->where('metadata->reverses_payment', $payment->ulid)->sum('amount'));
    }
}
