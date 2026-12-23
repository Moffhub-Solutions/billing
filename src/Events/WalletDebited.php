<?php

declare(strict_types=1);

namespace Moffhub\Billing\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Moffhub\Billing\Models\Wallet;
use Moffhub\Billing\Models\WalletTransaction;

/**
 * Credits were spent from a wallet (or removed by a negative adjustment).
 */
class WalletDebited
{
    use Dispatchable;

    public function __construct(
        public readonly Model $billable,
        public readonly Wallet $wallet,
        public readonly WalletTransaction $transaction,
    ) {}
}
