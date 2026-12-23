<?php

declare(strict_types=1);

namespace Moffhub\Billing\Refunds;

use DateTimeInterface;
use Moffhub\Billing\Contracts\PeriodGuard;

final class NullPeriodGuard implements PeriodGuard
{
    public function isOpen(DateTimeInterface $date): bool
    {
        return true;
    }
}
