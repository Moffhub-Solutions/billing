<?php

declare(strict_types=1);

namespace Moffhub\Billing\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Moffhub\Billing\Contracts\BillableInterface;
use Moffhub\Billing\Contracts\BillableResolver;

/**
 * The signed-in user when it is itself billable, otherwise the model returned
 * by the relation named in billing.billable_relation (none by default).
 */
class DefaultBillableResolver implements BillableResolver
{
    public function resolve(Request $request): (Model&BillableInterface)|null
    {
        /** @var object|null $user */
        $user = $request->user();

        if (! is_object($user)) {
            return null;
        }

        if ($user instanceof Model && $user instanceof BillableInterface) {
            return $user;
        }

        $relationConfig = config('billing.billable_relation');

        if (! is_string($relationConfig) || $relationConfig === '' || ! method_exists($user, $relationConfig)) {
            return null;
        }

        $resolved = $user->{$relationConfig};

        if ($resolved instanceof Model && $resolved instanceof BillableInterface) {
            return $resolved;
        }

        return null;
    }
}
