# Moffhub Billing

Feature-based subscription billing for Laravel with first-class African payment provider support.

Define plans, gate features, track usage, accept payments via PayOrchestra (orchestration backbone with smart routing, failover, and reconciliation) or directly through M-Pesa, Airtel Money, T-Kash, KCB, Equity, Co-op Bank, Stanbic, NCBA, IntaSend, Paystack, Flutterwave, or Pesapal — all through one package.

---

## Why This Package?

Laravel Cashier is Stripe-only. Spark is closed-source. Neither handles M-Pesa or feature-based gating.

This package gives you:

- **Feature gating** — gate routes by feature slug, not plan name. Plans are just bundles of features.
- **Usage metering** — track and enforce limits on metered features (API calls, OCR scans, entries/month)
- **Provider-agnostic payments** — PayOrchestra orchestration backbone, plus 13 standalone drivers: M-Pesa, Airtel Money, T-Kash, KCB BUNI, Equity Jenga, Co-op Bank, Stanbic, NCBA, IntaSend, Paystack, Flutterwave, Pesapal, or manual/cash — 14 providers behind one interface
- **Multi-channel checkout** — offer a curated set of providers (`BILLING_ENABLED_PROVIDERS`) and let customers pick at checkout via `GET /payments/options`
- **Automatic payment splitting** — amounts above a provider's per-transaction limit (e.g. M-Pesa 250k) are split into linked tranche payments that settle one invoice, respecting per-day caps
- **Prepaid credits**: an optional wallet per billable: top up through any provider, debit whatever a credit means in your app, with an append-only ledger and low-balance events (works beside subscriptions, per billable)
- **Subscription lifecycle** — trials, renewals, cancellation, pause/resume, plan upgrades with proration
- **Invoicing** — auto-generated invoices with line items, tax calculation, sequential numbering
- **Full REST API** — 32 endpoints for managing plans, subscriptions, usage, payments, and invoices
- **Event-driven** — every state change fires a Laravel event for integration with SMS, email, webhooks

## Quick Start

### 1. Install

```bash
composer require moffhub/billing
```

### 2. Publish & Migrate

```bash
php artisan vendor:publish --tag=billing-config
php artisan vendor:publish --tag=billing-migrations
php artisan migrate
```

Publishing migrations is safe to repeat: files you already have (matched by name, whatever their timestamp) are skipped, so after a package upgrade run the same command and only the new migrations are copied. `php artisan billing:health` warns when some are still unpublished, and a test can assert it with `(new \Moffhub\Billing\Services\MigrationAudit)->unpublished() === []`.

The package config is merged under your published `config/billing.php` key by key, so options added in a newer release work without re-publishing. Run `php artisan billing:config-diff` to see which keys your copy lacks (`--fail` for CI).

### 3. Add the Billable Trait

Add `Billable` to whichever model represents your paying entity (User, Team, Company, Organization). If the signed-in user is itself the billable nothing else is needed; if it belongs to the billable (for example `$user->company`) set `BILLING_BILLABLE_RELATION=company`; if neither fits (staff acting for a customer) implement `Moffhub\Billing\Contracts\BillableResolver` and point `billing.billable_resolver` at it:

```php
use Moffhub\Billing\Traits\Billable;

class Company extends Model
{
    use Billable;
}
```

### 4. Seed Plans & Features

```bash
php artisan billing:sync-plans --seed
```

Or create them programmatically:

```php
use Moffhub\Billing\Models\Plan;
use Moffhub\Billing\Models\Feature;

// Register features
Feature::create([
    'slug' => 'ocr_scanning',
    'name' => 'OCR Scanning',
    'type' => 'metered',       // boolean | metered | consumable
    'is_addon' => true,
    'addon_price' => 2000,     // KES 20.00 (in cents)
]);

// Create a plan
Plan::create([
    'ulid' => Str::ulid()->toBase32(),
    'name' => 'Standard',
    'slug' => 'standard',
    'base_price' => 750000,     // KES 7,500.00
    'billing_cycle' => 'monthly',
    'trial_days' => 14,
    'features' => ['gatebook', 'incidents', 'shifts', 'analytics_reports'],
    'limits' => [
        'max_posts' => 10,
        'max_guards' => 25,
        'ocr_scanning' => 100,
    ],
]);
```

### 5. Subscribe

```php
// Subscribe with a 14-day trial
$company->subscribe('standard')
    ->trialDays(14)
    ->provider('mpesa')
    ->create();

// Check subscription status
$company->subscribed();          // true
$company->onPlan('standard');    // true
$company->onTrial();             // true
```

### 6. Gate Features

**Middleware** — protect routes by feature or plan:

```php
// Require a specific feature (AND logic)
Route::middleware(['feature:ocr_scanning'])->group(function () {
    Route::post('ocr/scan', ScanController::class);
});

// Require one of several plans (OR logic)
Route::middleware(['plan:professional,enterprise'])->group(function () {
    Route::get('analytics/advanced', AnalyticsController::class);
});

// Combine feature access + usage limit enforcement
Route::middleware(['feature:ocr_scanning', 'usage:ocr_scanning'])->group(function () {
    Route::post('ocr/scan', ScanController::class);
});
```

**Blade** — show/hide UI elements:

```blade
@feature('shifts')
    <a href="/shifts">Shift Management</a>
@else
    <a href="/upgrade">Upgrade to unlock Shifts</a>
@endfeature

@plan('professional')
    <span class="badge">PRO</span>
@endplan
```

**In code** — check programmatically:

```php
if ($company->hasFeature('ocr_scanning')) {
    // perform scan
}

$remaining = $company->remainingQuota('ocr_scanning'); // 58
$percentage = $company->usagePercentage('ocr_scanning'); // 0.42
```

### 7. Track Usage

```php
use Moffhub\Billing\Services\UsageService;

$usage = app(UsageService::class);

// Record a usage event
$usage->record($company, 'ocr_scanning');

// Record with quantity and deduplication
$usage->record($company, 'ocr_scanning', quantity: 5, transactionId: 'scan-abc-123');

// Check limits
$usage->isWithinLimit($company, 'ocr_scanning'); // true/false
$usage->getUsage($company, 'ocr_scanning');      // 42
```

Usage alerts fire automatically at configurable thresholds (80%, 90%, 100%).

### 8. Accept Payments

```php
use Moffhub\Billing\PaymentManager;

$manager = app(PaymentManager::class);

// Charge via the default provider
$result = $manager->driver()->charge(750000, 'KES', [
    'phone' => '254712345678',    // for M-Pesa STK Push
]);

// Or specify a provider
$result = $manager->driver('paystack')->charge(750000, 'KES', [
    'email' => 'customer@example.com',
]);

// A recurring card subscription that Paystack bills each cycle (run once: php artisan billing:sync-plans --paystack).
// Paystack recurs cards only; for M-Pesa use a standing order (Ratiba). Both keep the same Subscription in step.
$checkout = app(\Moffhub\Billing\Services\PaystackSubscriptionService::class)
    ->start($company, 'starter', 'customer@example.com', ['callback_url' => $returnUrl]);
// Redirect to $checkout['metadata']['authorization_url']; the subscription appears after the first payment.

// Collect via KCB BUNI (M-Pesa, Airtel, T-Kash, VOOMA, or bank)
$result = $manager->driver('kcb')->charge(50000, 'KES', [
    'phone' => '0712345678',
    'payment_channel' => 'mpesa',  // mpesa, airtel, tkash, vooma, bank
    'reference' => 'INV-001',
]);

// Collect via Airtel Money
$result = $manager->driver('airtel')->charge(50000, 'KES', [
    'phone' => '0733123456',
    'reference' => 'INV-002',
]);

// Transfer via Co-op Bank PesaLink (to any Kenyan bank)
$result = $manager->driver('coopbank')->charge(100000, 'KES', [
    'destination_account' => '0011547896523',
    'bank_code' => '01',           // KCB
    'transfer_type' => 'pesalink',
]);

// Route through PayOrchestra — channel hint picks the right connector
$result = $company->chargeVia('mpesa', 750000, 'KES', [
    'phone' => '254712345678',
    'reference' => 'INV-001',
]);

$result = $company->chargeVia('card', 750000, 'KES', [
    'email' => 'customer@example.com',
    'reference' => 'INV-001',
]);

// PayOrchestra hosted checkout — redirect the payer
$session = $company->hostedPayment(750000, 'KES', [
    'description' => 'Invoice #INV-001',
    'success_url' => 'https://app.example.com/payment/success',
    'cancel_url' => 'https://app.example.com/payment/cancel',
]);

return redirect($session['session_url']);
```

### 9. Generate Invoices

```php
use Moffhub\Billing\Models\Invoice;

// Via API
POST /api/billing/invoices
{
    "items": [
        {"description": "Standard Plan - March 2026", "unit_price": 750000},
        {"description": "OCR Add-on - 42 scans",     "unit_price": 2100, "feature_slug": "ocr_scanning"}
    ],
    "tax_rate": 16.0
}

// Tax is calculated automatically (VAT 16% default for Kenya)
```

---

## API

The package ships with a full REST API. All endpoints are documented in [docs/API.md](docs/API.md).

| Resource | Endpoints | Description |
|----------|-----------|-------------|
| Plans | 5 | List, show, create, update, delete |
| Features | 6 | List, list add-ons, show, create, update, delete |
| Subscriptions | 8 | Subscribe, current, change plan, cancel, pause, resume |
| Add-ons | 3 | List, enable, disable |
| Usage | 3 | Summary, detail, record |
| Payments | 4 | List, initiate, show, refund |
| Invoices | 6 | List, create, show, send, void, mark-paid |
| Webhooks | 13 | M-Pesa, Paystack, Flutterwave, Pesapal, Airtel, T-Kash, KCB, Jenga, Co-op, Stanbic, NCBA, IntaSend, PayOrchestra callbacks |

Routes are configurable:

```php
// config/billing.php
'routes' => [
    'enabled' => true,
    'prefix' => 'api/billing',
    'middleware' => ['api', 'auth:sanctum'],
    'rate_limit' => 60,
],
```

---

## Payment Providers

| Provider | Driver | Payment Methods |
|----------|--------|-----------------|
| **PayOrchestra** ⭐ | `payorchestra` | Multi-channel via backbone — routes to M-Pesa, cards, bank transfers, etc. with smart routing, failover, reconciliation, hosted checkout |
| **M-Pesa** | `mpesa` | STK Push, C2B, B2C |
| **Airtel Money** | `airtel` | C2B collections, B2C disbursements |
| **T-Kash** | `tkash` | Telkom Kenya mobile money — collections, B2C disbursements |
| **KCB BUNI** | `kcb` | M-Pesa, Airtel, T-Kash, VOOMA, bank (multi-channel) |
| **Equity Jenga** | `jenga` | Cards, mobile money, bank transfers |
| **Co-op Bank** | `coopbank` | PesaLink (any bank), internal transfers, balance queries |
| **Stanbic Bank** | `stanbic` | STK Push, mobile money, bank transfers |
| **NCBA** | `ncba` | PesaLink, IPN Push |
| **IntaSend** | `intasend` | M-Pesa STK Push, cards, bank, PesaLink |
| **Paystack** | `paystack` | Cards, bank, mobile money |
| **Flutterwave** | `flutterwave` | Cards, M-Pesa, MTN MoMo, bank |
| **Pesapal** | `pesapal` | Cards, M-Pesa, Airtel Money |
| **Manual** | `manual` | Cash, bank transfer, cheque |

Providers without direct APIs (Telkom T-Kash, Family Bank, DTB) can be accessed through KCB BUNI, Pesapal, or Flutterwave. See [docs/PROVIDERS.md](docs/PROVIDERS.md) for full integration guides.

### Official API docs & webhook authentication

Each integration's official documentation, the webhook/callback authentication it offers, and the status endpoint used to re-query (confirm) a payment. Schemes were verified against the providers' own docs; where a provider does not sign callbacks, this package treats the callback as unverified and confirms the outcome via an asynchronous status re-query before settling (see [Webhook security](#webhook-security)).

| Provider | Official docs | Webhook auth | Status re-query |
|----------|---------------|--------------|-----------------|
| PayOrchestra | (backbone) | HMAC-SHA256 of `{timestamp}.{body}`, `X-PayOrchestra-Signature` and `X-PayOrchestra-Timestamp` | provider status API |
| M-Pesa (Daraja) | [developer.safaricom.co.ke](https://developer.safaricom.co.ke/) | None (unsigned) — URL secret + [IP allowlist](https://developer.safaricom.co.ke/) | STK Query `POST /mpesa/stkpushquery/v1/query` |
| Airtel Money | [developers.airtel.africa](https://developers.airtel.africa/documentation/collection-apis/2.0) | Optional body `hash` (HMAC, if enabled) | `GET /standard/v1/payments/{id}` |
| T-Kash | [telkom.co.ke/t-kash](https://telkom.co.ke/t-kash-getting-started/) (no public API portal) | None (unsigned) | request from Telkom |
| KCB BUNI | [developer.buni.kcbgroup.com](https://developer.buni.kcbgroup.com/) | `Signature` header (algorithm per IPN onboarding) | per onboarding |
| Equity Jenga | [developer.jengahq.io](https://developer.jengahq.io/) | SHA-256/RSA `signature` ([guide](https://developer.jengahq.io/guides/account-alerts/generate-signature)) | [STK Push Query](https://developer.jengahq.io/api-explorer/receive-money/mpesa-stk-push/wallet-based-settlement/mpesa-stk-push-query-order-status) |
| Co-op Bank | [developer.co-opbank.co.ke](https://developer.co-opbank.co.ke/) | None — IP allowlist | Transaction Status Enquiry |
| Stanbic Bank | [sandbox.stanbicbank.co.ke](https://sandbox.stanbicbank.co.ke/) | Not publicly documented (treat unsigned) | Retrieve Transaction Status API |
| NCBA | [ke.ncbagroup.com/.../api-solutions](https://ke.ncbagroup.com/payment-solution/api-solutions/) | Not publicly documented (treat unsigned) | per onboarding |
| IntaSend | [developers.intasend.com](https://developers.intasend.com/docs/setup) | Shared `challenge` value (not HMAC) | `POST /api/v1/payment/status/` |
| Paystack | [paystack.com/docs](https://paystack.com/docs/payments/webhooks/) | HMAC-SHA512, `x-paystack-signature` | [`GET /transaction/verify/{ref}`](https://paystack.com/docs/api/transaction/#verify) |
| Flutterwave | [developer.flutterwave.com](https://developer.flutterwave.com/docs/webhooks) | v3: static secret-hash `verif-hash` | [`GET /v3/transactions/{id}/verify`](https://developer.flutterwave.com/v3.0/reference/verify-transaction) |
| Pesapal | [developer.pesapal.com](https://developer.pesapal.com/) | None — [re-query](https://developer.pesapal.com/how-to-integrate/e-commerce/api-30-json/gettransactionstatus) | `GetTransactionStatus?orderTrackingId=` |

> Bank callback signing (KCB, Stanbic, NCBA, Co-op) is largely undocumented publicly; obtain the exact scheme from your onboarding pack. Until a signature is configured, these and the unsigned mobile-money providers settle only via the re-query confirmation path.

### Webhook security

Callback routes are public, so the package never trusts a raw callback to move money:

1. **IP allowlist** (optional, per provider) — `billing.webhooks.providers.<name>.ip_allowlist`; requests from other IPs are rejected.
2. **Verified callbacks** — a valid provider signature, or a configured shared secret (`billing.webhooks.providers.<name>.secret`, sent as `?secret=` on the registered URL or an `X-Webhook-Secret` header) — settle inline.
3. **Unverified callbacks** — enqueue an async job that re-queries the provider's own status API and settles **only on a confirmed result**, so a forged or replayed callback settles nothing. Controlled by `billing.webhooks.confirm_unverified` (default on) with retry backoff `billing.webhooks.confirm_backoff`.

All providers implement `PaymentProviderInterface`:

```php
interface PaymentProviderInterface
{
    public function charge(int $amount, string $currency, array $options = []): array;
    public function refund(string $providerPaymentId, ?int $amount = null, array $options = []): array;
    public function getPaymentStatus(string $providerPaymentId): string;
    public function verifyWebhook(Request $request): bool;
    public function parseWebhook(Request $request): array;
    public function isConfigured(): bool;
    public function getName(): string;
}
```

Add your own provider:

```php
class MyProvider extends BasePaymentProvider
{
    public function charge(int $amount, string $currency, array $options = []): array
    {
        // Your implementation
        return ['success' => true, 'provider_payment_id' => '...', 'status' => 'completed', ...];
    }

    public function getName(): string { return 'my-provider'; }
    public function isConfigured(): bool { return true; }
}
```

---

## M-Pesa Ratiba (standing orders)

M-Pesa Ratiba is Safaricom's Daraja standing order API. Your system asks Safaricom to create a standing order on the customer's M-Pesa profile, the customer approves it once on their phone, and Safaricom then debits them on the schedule into your paybill or till. Frequencies: one-off, daily, weekly, monthly, bi-monthly, quarterly, half-yearly, yearly (`StandingOrderFrequency`).

> **Verify against Safaricom docs before go-live.** The create endpoint (`/standingorder/v1/createStandingOrderExternal`) and its request fields (`StandingOrderName`, `StartDate`, `EndDate` as `YYYYMMDD`, `BusinessShortCode`, `TransactionType`, `ReceiverPartyIdentifierType` 4=paybill 2=till, `Amount`, `PartyA`, `CallBackURL`, `AccountReference` max 12, `TransactionDesc` max 13, `Frequency` 1-8) follow the public Daraja documentation. These are NOT confirmed publicly and are configurable or parsed permissively: the cancel and status endpoints (null by default), the `TransactionType` strings, the exact callback payload, and how individual debits are reported (the package accepts a Ratiba result body or a paybill C2B confirmation matched on `BillRefNumber` = the order's account reference). Test every path in the sandbox with your own Daraja app first.

### Prerequisites

- Your own paybill or till, with a signed Safaricom contract. Ratiba is a commercial API that Safaricom enables per shortcode after a go-live request (apisupport@safaricom.co.ke).
- A Daraja app with the M-Pesa Ratiba product for sandbox testing.
- The same `MPESA_*` credentials the STK Push driver uses.

### Configuration

```env
MPESA_RATIBA_ENABLED=true                 # default false; no Daraja call is made while false
MPESA_RATIBA_CALLBACK_URL=https://app.example.com/billing/webhooks/mpesa/ratiba?secret=CHANGE_ME
MPESA_RATIBA_CALLBACK_SECRET=CHANGE_ME    # must match the ?secret= on the URL (or X-Webhook-Secret)
MPESA_RATIBA_TRANSACTION_TYPE=paybill     # paybill|till
MPESA_RATIBA_DEFAULT_FREQUENCY=monthly
# Only when Safaricom gives you the paths:
MPESA_RATIBA_CANCEL_PATH=
MPESA_RATIBA_STATUS_PATH=
```

Run `php artisan migrate` (adds `billing_standing_orders` and `billing_standing_order_executions`). Webhook URL: `POST {billing.webhooks.prefix}/mpesa/ratiba`. Safaricom does not sign callbacks, so the route refuses everything unless the shared secret matches or the caller IP is in `billing.providers.mpesa.ratiba.ip_allowlist`. Schedule the sweep: `$schedule->command('billing:reconcile-standing-orders')->hourly();`

### Usage

```php
use Moffhub\Billing\Services\StandingOrderService;

$orders = app(StandingOrderService::class);

// 1. After the customer ticks the consent box (store the proof):
$order = $orders->createForSubscription($subscription, '0712345678', [
    'consent' => true,
    'consent_ip' => $request->ip(),
    'consent_user_agent' => $request->userAgent(),
]);
// $order->status is 'pending' until the customer approves on their phone.

// 2. Price change: cancel + recreate (the customer approves the new order again).
$new = $orders->changeAmount($order, 750_000);

// 3. Cancel.
$orders->cancel($order, 'user_request');
```

Listen for `StandingOrderActivated`, `StandingOrderExecuted`, `StandingOrderFailed`, `StandingOrderCancelled`. Each successful debit (deduplicated on the provider transaction id) records a `Payment`, extends the subscription period, and fires `PaymentReceived` and `SubscriptionRenewed`. A failed or missed debit increments `failure_count`, fires `PaymentFailed` and `StandingOrderFailed`, and after `ratiba.max_failures` the order is marked `failed`. To add a flat fee to the fixed amount call `StandingOrderService::resolveAmountUsing(fn (Subscription $s, StandingOrderFrequency $f): int => ...)`. Metered usage cannot ride on a standing order: invoice it separately.

### Consent text

Show this (or your lawyer's version) next to the approval checkbox and keep the stored `consent_at`, IP and user agent: "I authorise {Business} to set up an M-Pesa standing order on my number {phone} for KES {amount} {frequency} until I cancel. I will approve it on my phone and can cancel it at any time from my M-Pesa menu."

### Limitations

- The amount is fixed; a price change needs `changeAmount()` and a fresh customer approval. Until the old order is cancelled at Safaricom the customer may hold both: where no cancel endpoint is configured the old order is flagged `provider_cancel_pending` in its metadata and must be cancelled by the customer or via Safaricom.
- The customer can cancel or lose funds at any time; cancellation by the customer is only noticed through a callback or `billing:reconcile-standing-orders`.
- Failed debits (insufficient funds) are reported, not retried by the package.

---

### Prepaid credits (wallet)

An optional prepaid balance per billable, next to subscriptions. A credit is whatever your app says (1 SMS, 3 SMS segments, 1 lookup); you debit the integer, the package keeps the books.

```php
$client->addCredits(500, WalletSource::FreeTrial);
$client->chargeCredits(3, key: "sms-{$message->id}"); // throws InsufficientCreditsException (402)
$client->walletBalance();
```

Row-locked, idempotent on a key, append-only ledger, optional overdraft, low-balance events, credit packs paid through any provider, and refund clawback. See [docs/WALLET.md](docs/WALLET.md).

## Events

Every state change fires a Laravel event so you can integrate with your SMS, email, analytics, or approval workflows.

| Event | Fired When | Payload |
|-------|-----------|---------|
| `SubscriptionCreated` | New subscription | `$subscription` |
| `SubscriptionCancelled` | Subscription cancelled | `$subscription`, `$immediately` |
| `SubscriptionRenewed` | Subscription renewed | `$subscription` |
| `PlanChanged` | Plan upgrade/downgrade | `$subscription`, `$oldPlan`, `$newPlan` |
| `PaymentReceived` | Successful payment | `$payment` |
| `PaymentFailed` | Failed payment | `$payment`, `$reason` |
| `UsageLimitApproaching` | Usage hits 80/90/100% | `$billable`, `$featureSlug`, `$percentage` |
| `FeatureAccessDenied` | Unauthorized feature access | `$billable`, `$featureSlug`, `$reason` |
| `WalletCredited` / `WalletDebited` | Credits added or spent | `$billable`, `$wallet`, `$transaction` |
| `WalletLowBalance` | A spend took the wallet to its threshold (once per crossing) | `$billable`, `$wallet`, `$threshold`, `$balance` |
| `WalletDepleted` | A spend took the wallet to zero or below | `$billable`, `$wallet`, `$balance` |

Example listener:

```php
// In EventServiceProvider
protected $listen = [
    PaymentReceived::class => [SendPaymentReceiptSms::class],
    UsageLimitApproaching::class => [SendUsageWarningNotification::class],
];
```

---

## Upgrading to 0.2.0

```bash
php artisan vendor:publish --tag=billing-migrations
php artisan migrate
```

- `billing.billable_relation` and `billing.billable_model` now default to `null` (they were `company` and `App\Models\Company`). If you relied on the old defaults set `BILLING_BILLABLE_RELATION=company` and `BILLING_BILLABLE_MODEL`.
- `AirtelMoneyProvider::refund()` now refunds the collection through Airtel's refund API. Before it sent a disbursement; that is now `disburse()`.
- New: prepaid wallet ([docs/WALLET.md](docs/WALLET.md)), `BillableResolver`, `InvoiceService::nextInvoiceNumber()`. See `CHANGELOG.md` for everything else.

## Configuration

Publish the config file:

```bash
php artisan vendor:publish --tag=billing-config
```

Key settings:

```php
return [
    'currency' => 'KES',                    // Default currency (ISO 4217)
    'default_provider' => 'mpesa',           // Default payment provider
    'billable_model' => App\Models\Company::class, // null by default; set it (BILLING_BILLABLE_MODEL) when the package must create billables itself
    'billable_relation' => null,             // e.g. 'company' when $user->company is the billable (BILLING_BILLABLE_RELATION)
    'billable_resolver' => null,             // class implementing Contracts\BillableResolver, for custom lookups

    'tax' => [
        'enabled' => true,
        'default_rate' => 16.0,              // Kenya VAT
    ],

    'features' => [
        'cache_ttl' => 300,                  // Feature access cache (seconds)
    ],

    'usage' => [
        'alert_thresholds' => [80, 90, 100], // Fire events at these %
        'allow_overage' => false,            // Hard-stop or allow over-limit
    ],

    'subscriptions' => [
        'grace_period_days' => 7,            // Days before cancelling past-due
        'dunning_schedule' => [1, 3, 7],     // Retry failed charges on these days
        'allow_pause' => true,
    ],

    'providers' => [
        'payorchestra' => [
            'base_url' => env('PAYORCHESTRA_URL', 'https://backbone.payorchestra.com'),
            'api_key' => env('PAYORCHESTRA_API_KEY'),
            'org_id' => env('PAYORCHESTRA_ORG_ID'),
            'webhook_secret' => env('PAYORCHESTRA_WEBHOOK_SECRET'),
        ],
        'mpesa' => [
            'consumer_key' => env('MPESA_CONSUMER_KEY'),
            'consumer_secret' => env('MPESA_CONSUMER_SECRET'),
            'shortcode' => env('MPESA_SHORTCODE'),
            // ...
        ],
        // airtel, kcb, jenga, coopbank, stanbic, ncba, intasend,
        // paystack, flutterwave, pesapal, manual
    ],
];
```

---

## Artisan Commands

```bash
# Seed default plans and features
php artisan billing:sync-plans --seed

# List current plans and features
php artisan billing:sync-plans

# Health check — providers, subscriptions, config
php artisan billing:health
```

---

## Connecting to PayOrchestra

A product connects to the PayOrchestra backbone with a single-use code, with no keys to copy. On the backbone, an admin issues a code (`pcn_...`) and gets a link like `https://your-app/admin/settings/payments?connect=<code>&backbone=<url-encoded backbone URL>`. Then:

```bash
php artisan billing:payorchestra-connect                      # asks for the code, hidden
php artisan billing:payorchestra-connect --link="<the link>"  # or paste the whole link
php artisan billing:payorchestra-connect --ping               # re-run the signed test callback
php artisan billing:payorchestra-connect --disconnect --force
```

The same flow is available to your own admin screen through `Services\PayOrchestraConnector` (`connect()`, `ping()`, `disconnect()`). Credentials are kept by a `Contracts\PayOrchestraCredentialStore` (default: your `.env`; swap it with `billing.payorchestra.credential_store`). Only hosts in `billing.payorchestra.connect_hosts` (`PAYORCHESTRA_CONNECT_HOSTS`, default `pay.moffhubsolutions.com`) are ever contacted, over https. The product still has to be switched on in the backbone console. Details, safety rules and a custom store example: [docs/PAYORCHESTRA_CONNECT.md](docs/PAYORCHESTRA_CONNECT.md).

---

## Non-custodial by design

The package is designed so that the platform does not hold funds: payments settle into accounts the merchant (the county) owns, and the package only records, routes, reconciles and instructs. `DestinationGuard` refuses a settlement destination marked as platform-owned and allows a `demo` owner only outside production. See [docs/NON_CUSTODIAL.md](docs/NON_CUSTODIAL.md). A county or bidder should get its own legal opinion on licensing.

## Architecture

See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for the full code map, entity relationships, data flow diagrams, and event map.

Key design decisions:

- **Polymorphic billable** — `Billable` trait works on any Eloquent model via `morphMany`. Your billing entity can be User, Team, Company, or Organization.
- **Feature slugs over plan names** — gate access by feature (`hasFeature('shifts')`) not plan (`onPlan('professional')`). This means plan restructuring doesn't break your code.
- **JSON features/limits on Plan** — features are stored as a JSON array on the plan, limits as a JSON object. No pivot tables, no joins. Fast reads, easy to reason about.
- **Usage deduplication** — `transaction_id` on usage events prevents double-counting (idempotent recording).
- **Provider Manager pattern** — `PaymentManager` extends Laravel's `Manager` class. Same driver pattern as `Mail`, `Queue`, `Cache`. Add providers without changing core code.
- **Event-driven integration** — the package fires events, never imports other packages. SMS, approvals, and USSD integration happen via listeners in your app.

---

## Testing

```bash
cd packages/moffhub/billing
composer install
vendor/bin/phpunit
```

**716 tests, 1,840 assertions** covering:
- Plan CRUD, feature checking, limits
- Subscription lifecycle (create, trial, cancel, pause/resume)
- Feature gating via Billable trait
- Usage recording, deduplication, limit enforcement
- All 13 payment providers (charge, refund, status, webhooks) including PayOrchestra orchestration
- Invoice generation, tax calculation, proration
- Coupon and promotion code logic
- Admin bypass, encryption, event dispatching

---

## Ecosystem

This package is part of the Moffhub Laravel package suite:

| Package | Purpose | Integration |
|---------|---------|-------------|
| [moffhub/billing](.) | Subscriptions, feature gating, payments | Core |
| [moffhub/maker-checker](../maker-checker) | Approval workflows | Gate high-value billing actions (refunds, plan changes) |
| [moffhub/sms-handler](../sms-handler) | Multi-provider SMS | Send payment receipts, usage warnings, invoice reminders |
| [moffhub/ussd](../ussd) | USSD menus | "Check balance", "Upgrade plan" via USSD |

The packages are fully decoupled — billing fires events, your app wires them to SMS, approvals, or USSD as needed.

---

## Requirements

- PHP 8.3+
- Laravel 12.0+
- A database (MySQL, PostgreSQL, SQLite)

---

## License

MIT
