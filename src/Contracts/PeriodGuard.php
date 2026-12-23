<?php

declare(strict_types=1);

namespace Moffhub\Billing\Contracts;

use DateTimeInterface;

/**
 * Lets a host with accounting periods say whether a date is still open. The
 * refund reverser asks it about the original payment's date (a closed one gets
 * an adjustment entry dated today) and about today (closed: the reversal is
 * refused). The default binding treats every date as open.
 */
interface PeriodGuard
{
    public function isOpen(DateTimeInterface $date): bool;
}
