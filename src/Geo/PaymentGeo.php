<?php

declare(strict_types=1);

namespace Moffhub\Billing\Geo;

use Moffhub\Billing\Models\Payment;

/**
 * Fills the collection point of a payment (lat, lng, accuracy_m, device_id) as
 * it is created. Source order: attributes already set by the caller, the
 * payment metadata (latitude, longitude, accuracy or accuracy_meters,
 * device_serial), then the current request (same keys plus the X-Device-Id
 * header). Out of range or half a point is dropped, never stored. Enabled by
 * config `billing.geo.capture` (default true); gateway payments simply carry none.
 */
final class PaymentGeo
{
    public static function fill(Payment $payment): void
    {
        if (config('billing.geo.capture', true) === false) {
            return;
        }

        $meta = $payment->metadata ?? [];

        $lat = self::coordinate($payment->lat ?? self::first($meta, ['latitude', 'lat']) ?? self::fromRequest(['latitude', 'lat']), 90.0);
        $lng = self::coordinate($payment->lng ?? self::first($meta, ['longitude', 'lng']) ?? self::fromRequest(['longitude', 'lng']), 180.0);

        if ($lat === null || $lng === null) {
            $lat = $lng = null;
        }

        $payment->lat = $lat !== null ? number_format($lat, 7, '.', '') : null;
        $payment->lng = $lng !== null ? number_format($lng, 7, '.', '') : null;

        if ($lat === null) {
            $payment->accuracy_m = null;
        } else {
            $accuracy = $payment->accuracy_m ?? self::first($meta, ['accuracy_meters', 'accuracy']) ?? self::fromRequest(['accuracy_meters', 'accuracy']);
            $payment->accuracy_m = is_numeric($accuracy) && (float) $accuracy >= 0 && (float) $accuracy < 1_000_000
                ? number_format((float) $accuracy, 2, '.', '')
                : null;
        }

        if ($payment->device_id === null) {
            $device = self::first($meta, ['device_serial']) ?? self::header();

            if (is_string($device) && $device !== '') {
                $payment->device_id = mb_substr($device, 0, 64);
            }
        }
    }

    private static function coordinate(mixed $value, float $limit): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $float = (float) $value;

        return abs($float) <= $limit ? $float : null;
    }

    /**
     * @param  array<array-key, mixed>  $source
     * @param  list<string>  $keys
     */
    private static function first(array $source, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (isset($source[$key]) && $source[$key] !== '') {
                return $source[$key];
            }
        }

        return null;
    }

    /** @param  list<string>  $keys */
    private static function fromRequest(array $keys): mixed
    {
        if (! app()->bound('request')) {
            return null;
        }

        return self::first(request()->only($keys), $keys);
    }

    private static function header(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        $value = request()->header('X-Device-Id');

        return is_string($value) ? $value : null;
    }
}
