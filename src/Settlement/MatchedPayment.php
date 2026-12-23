<?php

declare(strict_types=1);

namespace Moffhub\Billing\Settlement;

/** The host's payment a settlement line was matched to (amount in minor units). */
final readonly class MatchedPayment
{
    public function __construct(public int|string $id, public int $amount) {}
}
