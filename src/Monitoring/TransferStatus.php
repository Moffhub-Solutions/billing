<?php

declare(strict_types=1);

namespace Moffhub\Billing\Monitoring;

enum TransferStatus: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Breach = 'breach';
}
