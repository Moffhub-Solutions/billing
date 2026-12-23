<?php

declare(strict_types=1);

namespace Moffhub\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Moffhub\Billing\Monitoring\AccountTransferStatus;

/** Collections sat in an account beyond the day limit (County Revenue Fund rule). */
class TransferOverdue
{
    use Dispatchable;

    public function __construct(public readonly AccountTransferStatus $status) {}
}
