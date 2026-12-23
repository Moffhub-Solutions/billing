<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/** A parsed settlement: batch identity, declared net (minor units) and its lines. */
final readonly class SettlementFile
{
    /** @param list<SettlementLine> $lines */
    public function __construct(
        public string $batchRef,
        public string $settlementDate,
        public ?int $declaredNet,
        public array $lines,
    ) {}
}
