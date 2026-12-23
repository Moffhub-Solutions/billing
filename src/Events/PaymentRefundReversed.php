<?php

declare(strict_types=1);

namespace Moffhub\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Moffhub\Billing\Models\Payment;

/**
 * A gateway refund was reversed in the package ledger as a negative payment.
 * The host listens to restore its own balances (bill, split, receipts) and
 * notify the payer. $adjustment is true when the original payment's period was
 * closed, so the reversal is an adjustment entry dated today. Amount in minor units.
 */
class PaymentRefundReversed
{
    use Dispatchable;

    public function __construct(
        public readonly Payment $original,
        public readonly Payment $reversal,
        public readonly int $amount,
        public readonly bool $full,
        public readonly string $reason,
        public readonly bool $adjustment = false,
    ) {}
}
