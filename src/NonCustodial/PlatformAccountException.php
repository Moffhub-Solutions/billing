<?php

declare(strict_types=1);

namespace Moffhub\Billing\NonCustodial;

use RuntimeException;

/** A settlement destination or merchant credential is not owned by the county. */
final class PlatformAccountException extends RuntimeException
{
    public function __construct(public readonly DestinationVerdict $verdict)
    {
        parent::__construct($verdict->reason);
    }
}
