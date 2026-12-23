<?php

declare(strict_types=1);

namespace Moffhub\Billing\Contracts;

use Moffhub\Billing\Settlement\MatchedPayment;

/**
 * What the host app tells the SettlementReconciler about its own payments.
 * Implement it against your payments table; the reconciler holds no state.
 */
interface SettlementLedger
{
    /** The host payment for a provider payment reference or invoice number, or null. */
    public function findPayment(?string $paymentReference, ?string $invoiceNumber): ?MatchedPayment;

    /** Whether an earlier batch already accounted for this reference. */
    public function alreadySettled(?string $paymentReference, ?string $invoiceNumber): bool;
}
