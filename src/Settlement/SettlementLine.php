<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/** One collected payment inside a settlement. Amounts are minor units (cents). */
final readonly class SettlementLine
{
    public function __construct(
        public ?string $paymentReference,
        public ?string $invoiceNumber,
        public ?string $clientInvoiceRef,
        public ?string $paidAt,
        public int $gross,
        public int $fee,
        public int $net,
    ) {}

    public function key(): ?string
    {
        return $this->paymentReference ?? $this->invoiceNumber;
    }
}
