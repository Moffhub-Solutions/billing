<?php

declare(strict_types=1);

namespace Moffhub\Billing\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Moffhub\Billing\Models\Wallet;

/**
 * A wallet fell to or below its low-balance threshold. Fires once per crossing,
 * and again only after the balance has been topped up above the threshold.
 */
class WalletLowBalance
{
    use Dispatchable;

    public function __construct(
        public readonly Model $billable,
        public readonly Wallet $wallet,
        public readonly int $threshold,
        public readonly int $balance,
    ) {}
}
