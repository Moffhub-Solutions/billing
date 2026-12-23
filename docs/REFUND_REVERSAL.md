# Refund reversal

When a gateway refunds a payment, reverse it in the ledger without editing history.

- `Refunds\RefundReversal::plan($paid, $refundedTotal, $alreadyReversed)` is the idempotent arithmetic. The gateway reports the cumulative refunded total (null means all); only the part not yet reversed is posted, so redelivered callbacks and a partial refund followed by a larger total never double reverse.
- `Refunds\RefundReverser::reverse(Payment $payment, ?int $refundedTotal, string $reason)` posts a negative `Payment` (status refunded, metadata `reverses_payment`), links a full refund through `metadata.reversed_by_payment`, marks the original refunded, and fires `Events\PaymentRefundReversed` after commit. Returns a `ReversalResult` (`reversed`, `already_reversed`, `not_reversible`).
- Host work (bill balance, department split, receipts, notifying the payer) belongs in a listener for `PaymentRefundReversed` (`original`, `reversal`, `amount`, `full`, `reason`, `adjustment`).
- `Contracts\PeriodGuard::isOpen($date)`: bind your own to enforce closed periods. A closed original period yields an adjustment entry dated today (`adjustment: true`); a closed today throws `Exceptions\PeriodClosedException`. The default `NullPeriodGuard` treats every date as open.

The refund itself is executed by the gateway against the merchant account that received the payment (the same credentials as the charge), never from a platform pool. This reversal only mirrors it in the ledger. See [NON_CUSTODIAL.md](NON_CUSTODIAL.md).
