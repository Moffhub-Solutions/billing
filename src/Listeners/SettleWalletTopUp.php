<?php

declare(strict_types=1);

namespace Moffhub\Billing\Listeners;

use Moffhub\Billing\Events\PaymentReceived;
use Moffhub\Billing\Events\PaymentRefundReversed;
use Moffhub\Billing\Services\WalletTopUpService;

/**
 * Credits a wallet when a top-up payment completes and claws the credits back
 * when the payment is refunded. Payments that are not top-ups are ignored.
 */
class SettleWalletTopUp
{
    public function __construct(protected WalletTopUpService $topUps) {}

    public function handlePaymentReceived(PaymentReceived $event): void
    {
        $this->topUps->complete($event->payment);
    }

    public function handleRefundReversed(PaymentRefundReversed $event): void
    {
        if ($event->full) {
            $this->topUps->reversePayment($event->original);

            return;
        }

        // A partial reversal: the original payment's running refunded total when the
        // host records one, otherwise this reversal alone.
        $running = $event->original->metadata['refunded_amount'] ?? null;

        $this->topUps->reversePayment($event->original, max(abs($event->amount), is_numeric($running) ? (int) $running : 0));
    }
}
