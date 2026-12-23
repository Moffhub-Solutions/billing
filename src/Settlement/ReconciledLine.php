<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/**
 * One reconciled row. kind "payment" carries the gross; kind "fee" is the
 * convenience fee as its own line (negative net) so the host can post it as an
 * expense or fee line rather than netting it out of revenue.
 */
final readonly class ReconciledLine
{
    public function __construct(
        public string $kind,
        public ?string $paymentReference,
        public ?string $invoiceNumber,
        public ?string $clientInvoiceRef,
        public ?string $paidAt,
        public int $gross,
        public int $fee,
        public int $net,
        public int|string|null $paymentId,
        public LineStatus $status,
        public ?string $note,
    ) {}
}
