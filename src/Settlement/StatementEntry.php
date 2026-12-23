<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/** A bank or CBK statement line as the sweep matcher needs it (minor units). */
final readonly class StatementEntry
{
    public function __construct(
        public int|string $id,
        public string $direction,
        public int $amount,
        public string $valueDate,
        public string $description = '',
        public string $reference = '',
        public string $bankReference = '',
        public bool $claimed = false,
    ) {}
}
