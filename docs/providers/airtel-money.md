# Airtel Money provider

Driver key `airtel`, class `Moffhub\Billing\Providers\AirtelMoneyProvider`. Airtel Africa Open API
(https://developers.airtel.africa/documentation, a rendered portal; the shape is the long-standing public one). UAT host
`openapiuat.airtel.africa`, production `openapi.airtel.africa`. Status: implemented to that shape, never run against a
live Airtel account.

| Capability | API |
|---|---|
| Collection (USSD push) | `POST /auth/oauth2/token`, `POST /merchant/v2/payments/` with `X-Country`, `X-Currency` |
| Status | `GET /standard/v1/payments/{id}`: `TS` completed, `TF`/`TE` failed, `TIP`/`TA` pending |
| Callback | Unsigned, so `verifyWebhook()` is `false` and the controller confirms via status |
| Refund | `POST /standard/v1/payments/refund` with the `airtel_money_id` read from the status call. Whole collection only; a partial amount is refused |
| Payout | `disburse()` (`/standard/v2/disbursements/`); needs the merchant `pin` already RSA-encrypted with Airtel's key |

Changes in v0.2.0: `refund()` now calls the refund API (it used to send a B2C disbursement, which paid out rather than
returned money; that is now `disburse()`), status uses `/standard/v1/`, and `X-Currency` is sent. Amounts: Airtel's status
and callback carry no amount, so hosts should compare the payment's own amount before settling.

Env: `AIRTEL_CLIENT_ID`, `AIRTEL_CLIENT_SECRET`, `AIRTEL_ENVIRONMENT`, `AIRTEL_CALLBACK_URL`, `AIRTEL_COUNTRY`,
`AIRTEL_CURRENCY`. Needs Airtel Money merchant credentials. Webhook route `{prefix}/airtel`.
