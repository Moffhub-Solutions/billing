<?php

declare(strict_types=1);

namespace Moffhub\Billing\Refunds;

use Moffhub\Billing\Models\Payment;

final readonly class ReversalResult
{
    public const string REVERSED = 'reversed';

    public const string ALREADY_REVERSED = 'already_reversed';

    public const string NOT_REVERSIBLE = 'not_reversible';

    public function __construct(public string $status, public int $reversed, public ?Payment $reversal) {}
}
