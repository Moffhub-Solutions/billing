# Equitel provider

Driver key `equitel`, class `Moffhub\Billing\Providers\EquitelProvider` (extends `JengaProvider`). Equitel is Equity's
mobile wallet; collections go through Equity's Jenga API, https://developer.jengaapi.io (UAT
`https://uat.finserve.africa`, production `https://api.finserve.africa`).

**Status: contract assumed, never run against Equity.** The Jenga portal is a rendered site that could not be read
automatically. Every path and body shape lives in `Providers\Support\EquitelMapper`, the one class to change at
onboarding. Reuses JengaProvider's merchant credentials, RSA `signature` header and phone formatting.

| Capability | Status |
|---|---|
| Wallet push (`charge`) | STK push to the Equitel number, KES only, reference 1 to 50 chars |
| Status | `getPaymentStatus()`, `/v3-apis/transaction-api/v3.0/payments/{id}` |
| Callback | Hint only: `verifyWebhook()` is always `false`; the controller confirms via status |
| Refund / payout | Not implemented (fails closed) |

## Config (`billing.providers.equitel`) and env

`EQUITEL_DRIVER` (`live`/`sandbox`), `EQUITEL_API_KEY`, `EQUITEL_MERCHANT_CODE`, `EQUITEL_CONSUMER_SECRET`,
`EQUITEL_ACCOUNT_NUMBER`, `EQUITEL_MERCHANT_NAME`, `EQUITEL_PRIVATE_KEY_PATH` (RSA key registered with Equity),
`EQUITEL_ENVIRONMENT`, `EQUITEL_CALLBACK_URL`, `EQUITEL_BASE_URL`. Webhook route `{prefix}/equitel`.

## Sandbox

`driver=sandbox`: deterministic `SBX-EQT-...` ids, no network, outcome by `sandbox_outcome`.

## Needs

A Jenga merchant account (merchant code, consumer secret, API key, collection account number), an RSA signing key
registered with Equity, and the merchant's Jenga documentation to confirm the push and status shapes.
