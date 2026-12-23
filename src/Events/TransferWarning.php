<?php

declare(strict_types=1);

namespace Moffhub\Billing\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Moffhub\Billing\Monitoring\AccountTransferStatus;

/** Collections will breach the day limit within the warning window. */
class TransferWarning
{
    use Dispatchable;

    public function __construct(public readonly AccountTransferStatus $status) {}
}
