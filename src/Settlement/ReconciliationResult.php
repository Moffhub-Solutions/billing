<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/** The outcome for one batch. Amounts are minor units. */
final readonly class ReconciliationResult
{
    /** @param list<ReconciledLine> $lines */
    public function __construct(
        public string $batchRef,
        public string $settlementDate,
        public int $gross,
        public int $fee,
        public int $net,
        public ?int $declaredNet,
        public int $differenceCount,
        public array $lines,
    ) {}

    public function reconciled(): bool
    {
        return $this->differenceCount === 0;
    }

    public function status(): string
    {
        return $this->reconciled() ? 'reconciled' : 'has_differences';
    }

    public function declaredNetDifference(): ?int
    {
        return $this->declaredNet === null ? null : $this->declaredNet - $this->net;
    }

    /** @return list<ReconciledLine> */
    public function differences(): array
    {
        return array_values(array_filter($this->lines, static fn (ReconciledLine $l): bool => $l->status !== LineStatus::Matched));
    }

    /** @return list<ReconciledLine> */
    public function feeLines(): array
    {
        return array_values(array_filter($this->lines, static fn (ReconciledLine $l): bool => $l->kind === 'fee'));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'batch_ref' => $this->batchRef,
            'settlement_date' => $this->settlementDate,
            'status' => $this->status(),
            'gross_collected' => $this->gross / 100,
            'convenience_fees' => $this->fee / 100,
            'net_settled' => $this->net / 100,
            'declared_net' => $this->declaredNet !== null ? $this->declaredNet / 100 : null,
            'declared_net_difference' => $this->declaredNetDifference() !== null ? $this->declaredNetDifference() / 100 : null,
            'payments' => count(array_filter($this->lines, static fn (ReconciledLine $l): bool => $l->kind === 'payment')),
            'fee_expense_lines' => count($this->feeLines()),
            'differences' => array_map(static fn (ReconciledLine $l): array => [
                'kind' => $l->kind,
                'payment_reference' => $l->paymentReference,
                'invoice_number' => $l->invoiceNumber,
                'gross' => $l->gross / 100,
                'fee' => $l->fee / 100,
                'status' => $l->status->value,
                'note' => $l->note,
            ], $this->differences()),
        ];
    }
}
