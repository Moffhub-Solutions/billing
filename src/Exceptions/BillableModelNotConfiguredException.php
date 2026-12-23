<?php

declare(strict_types=1);

namespace Moffhub\Billing\Exceptions;

use RuntimeException;

class BillableModelNotConfiguredException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'No billable model is configured. Set billing.billable_model (BILLING_BILLABLE_MODEL) to the class that uses the Billable trait.'
        );
    }
}
