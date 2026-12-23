<?php

declare(strict_types=1);

namespace Moffhub\Billing\Refunds;

/** What a refund callback still has to reverse. Amounts are minor units. */
final readonly class ReversalPlan
{
    public function __construct(
        public int $paid,
        public int $target,
        public int $alreadyReversed,
        public int $delta,
        public bool $full,
    ) {}

    /** Nothing new to reverse: a redelivered callback, or a lower total than already reversed. */
    public function isNoop(): bool
    {
        return $this->delta <= 0;
    }
}
