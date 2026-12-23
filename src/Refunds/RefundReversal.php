<?php

declare(strict_types=1);

namespace Moffhub\Billing\Refunds;

/**
 * The arithmetic of an idempotent refund reversal. A gateway reports the
 * cumulative amount refunded on a payment (null means all of it); only the part
 * not yet reversed is posted, so a retried callback, the same total sent twice,
 * or a partial refund followed by a larger total never double reverses.
 */
final class RefundReversal
{
    public static function plan(int $paid, ?int $refundedTotal, int $alreadyReversed): ReversalPlan
    {
        $target = $refundedTotal === null ? $paid : min($paid, max(0, $refundedTotal));
        $delta = $target - $alreadyReversed;

        return new ReversalPlan($paid, $target, $alreadyReversed, $delta, $alreadyReversed + max(0, $delta) >= $paid);
    }
}
