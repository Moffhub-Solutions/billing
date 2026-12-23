<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Moffhub\Billing\Exceptions\BillableModelNotConfiguredException;
use Moffhub\Billing\Services\BillingService;
use Moffhub\Billing\Services\BillingSettings;

if (! function_exists('billing')) {
    /**
     * Get the billing service instance.
     */
    function billing(): BillingService
    {
        return app('billing');
    }
}

if (! function_exists('billing_setting')) {
    /**
     * Resolve a runtime-overridable billing setting.
     *
     * Resolution order: per-billable override, global override, then the
     * config/billing.php default. Use this (instead of config('billing.*'))
     * for values operators may change at runtime without a redeploy.
     */
    function billing_setting(string $key, mixed $default = null, ?Model $billable = null): mixed
    {
        /** @var BillingSettings $settings */
        $settings = app('billing.settings');

        return $settings->get($key, $default, $billable);
    }
}

if (! function_exists('billing_billable_model')) {
    /**
     * The configured billable model class (billing.billable_model).
     *
     * @return class-string<Model>
     *
     * @throws BillableModelNotConfiguredException when the app has not named one
     */
    function billing_billable_model(): string
    {
        $value = config('billing.billable_model');

        if (! is_string($value) || $value === '') {
            throw new BillableModelNotConfiguredException;
        }

        /** @var class-string<Model> $value */
        return $value;
    }
}

if (! function_exists('billing_table')) {
    /**
     * Resolve a billing table name from config (typed wrapper around config()).
     *
     * Migrations and queries call this to get a guaranteed-string table name
     * even when the application's config repository hasn't been narrowed by
     * static analysis.
     */
    function billing_table(string $key, string $default): string
    {
        $value = config('billing.tables.'.$key, $default);

        return is_string($value) ? $value : $default;
    }
}
