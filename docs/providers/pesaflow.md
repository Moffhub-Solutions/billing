# eCitizen (Pesaflow) provider

Driver key `pesaflow`, class `Moffhub\Billing\Providers\PesaflowProvider`. Lets eCitizen be the sole collector for
services a county has onboarded: the bill carries a Pesaflow invoice and the payment comes back by notification.

## Source and status

Pesaflow Integration Specification v1.5.0 (4 August 2023),
https://nsdcc.go.ke/wp-content/uploads/2025/12/PAYMENT-INTEGRATION-API-DOC.pdf (test host `https://test.pesaflow.com`).

Status: **implemented to the published specification, never run against a live Pesaflow.**

| Piece | Status |
|---|---|
| Token `POST /api/oauth/generate/token`, create invoice `POST /api/invoice/create` | Request published |
| Checkout iframe v2.1 form and `secureHash` | Published (`PesaflowSignature::checkoutString`) |
| Signed status query `GET /api/invoice/payment/status` (`api_client_id` + `ref_no`) | Request published; answer body assumed (`readStatus()`) |
| IPN field names | Published; `token_hash` formula NOT published (`PesaflowSignature::notificationString`, assumed) |
| Create-invoice response (`invoice_number`, `invoice_link`) | Assumed |
| Refunds | Not in the specification: `refund()` always fails closed. Raise refunds with the eCitizen Directorate |
| Settlement file | See docs/SETTLEMENT_RECONCILIATION.md (`SettlementParser`, layout assumed) |

## Trust model

An IPN is a hint. `verifyWebhook()` is `false` unless `notification_auth=token_hash` and the hash verifies, so the
package's `WebhookController` re-queries the signed status API (`getPaymentStatus()`) before anything settles. The
provider payment id is the Pesaflow invoice number; the bill reference is `client_invoice_ref`.

## Usage

```php
$result = Billing::driver('pesaflow')->charge(250000, 'KES', [
    'reference' => $bill->number,          // client_invoice_ref, 1 to 64 chars
    'return_url' => 'https://county.example/return',
    'phone' => '254712345678', 'name' => 'Jane Wanjiru', 'id_number' => '12345678',
]);
// $result['metadata']['checkout_form'] = ['action' => ..., 'fields' => [...signed...]]  (POST it)
// $result['metadata']['checkout_url']  = Pesaflow's own invoice link, when returned
```

## Config (`billing.providers.pesaflow`) and env

| Key | Env | Meaning |
|---|---|---|
| `driver` | `PESAFLOW_DRIVER` | `live` (default) or `sandbox` |
| `api_client_id`, `secret`, `key` | `PESAFLOW_API_CLIENT_ID`, `PESAFLOW_SECRET`, `PESAFLOW_KEY` | Per-currency client credentials (checkout and status signing) |
| `service_id` | `PESAFLOW_SERVICE_ID` | Registered service |
| `consumer_key`, `consumer_secret` | `PESAFLOW_CONSUMER_KEY`, `PESAFLOW_CONSUMER_SECRET` | Create Invoice API token |
| `environment` | `PESAFLOW_ENVIRONMENT` | `sandbox` or `production` |
| `callback_url` | `PESAFLOW_CALLBACK_URL` | IPN URL, `{billing.webhooks.prefix}/pesaflow` |
| `notification_auth` | `PESAFLOW_NOTIFICATION_AUTH` | `status_api` (default) or `token_hash` |
| `base_url` | `PESAFLOW_BASE_URL` | Override the host issued at onboarding |

## Sandbox

`driver=sandbox`: deterministic, no network. `charge()` returns an `SBX-PF-...` invoice and the signed checkout form;
`getPaymentStatus()` reads the outcome encoded in the id (`sandbox_outcome` option: `completed` default, `pending`,
`failed`). Refused when APP_ENV is production unless `billing.allow_sandbox_in_production`.

## What needs credentials or specs

eCitizen biller onboarding (all six credentials above), the production host, the status-answer body and the IPN
`token_hash` formula, and a Pesaflow settlement file sample.
