<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/** A settlement instruction to move money to a TSA or CRF account (minor units). */
final readonly class Sweep
{
    public function __construct(
        public int|string $id,
        public string $reference,
        public int $amount,
        public string $valueDate,
        public ?string $dispatcherReference = null,
    ) {}
}
