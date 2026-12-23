# Geo and device fields on payments

Migration `2026_12_03_000001_add_geo_columns_to_payments_table` adds nullable `lat`, `lng`, `accuracy_m` and `device_id` to the payments table (indexed). The `Payment` model fills them in a `creating` hook through `Geo\PaymentGeo::fill()`.

Source order: attributes the caller set, then metadata (`latitude`/`lat`, `longitude`/`lng`, `accuracy_meters`/`accuracy`, `device_serial`), then the current request (same keys plus the `X-Device-Id` header). Out of range values or half a point are dropped. Gateway payments carry none. Switch off with `billing.geo.capture` (`BILLING_GEO_CAPTURE`). Run `php artisan migrate`.
