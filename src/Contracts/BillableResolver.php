<?php

declare(strict_types=1);

namespace Moffhub\Billing\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Finds the billable a request acts for. Bind your own through
 * billing.billable_resolver when the signed-in user is not the billable.
 */
interface BillableResolver
{
    public function resolve(Request $request): (Model&BillableInterface)|null;
}
