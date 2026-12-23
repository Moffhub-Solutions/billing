# Prepaid wallet (credits)

A wallet is an integer balance of credits per billable, with an append-only ledger of every change. It sits next to subscriptions and invoices, never instead of them: the app decides per billable whether to charge a wallet, bill a plan, or both. The package never forces either.

This is the working core of the larger proposal in [WALLET_AND_BILLING_MODES.md](WALLET_AND_BILLING_MODES.md). Per-unit feature pricing, two-phase holds and postpaid metering from that proposal are not part of it yet.

## A credit is the app's definition

The package stores whole credits and debits whatever integer you pass. It does not know what a credit buys.

- an SMS API might debit 1 credit per message segment: 1 for a short text, 3 for a long one
- a lookup API might debit 1 credit per lookup
- a document service might debit 5 credits per page

Money enters only when a wallet is topped up, through a credit pack ("1000 credits for KES 4,000"). The price per credit is whatever the packs say, so bundles and discounts are just different packs.

## Using it

```php
use Moffhub\Billing\Enums\WalletSource;

// The Billable trait gives the billable these helpers.
$client->addCredits(500, WalletSource::FreeTrial, description: 'Welcome credits');

if ($client->canAfford(3)) {
    $client->chargeCredits(3, key: "sms-{$message->id}", description: 'SMS to +2547...');
}

$client->walletBalance(); // int
```

`chargeCredits()` throws `InsufficientCreditsException` (an HTTP 402) when the balance cannot cover it. Or use `Moffhub\Billing\Services\WalletService` directly:

```php
$wallets = app(WalletService::class);

$wallets->credit($client, 100, WalletSource::TopUp, idempotencyKey: 'payment:12');
$debit = $wallets->debit($client, 3, idempotencyKey: 'sms-77', description: 'SMS', metadata: ['to' => '...']);
$wallets->refund($debit);                       // all of it, idempotent
$wallets->refund($debit, 1, 'sms-77-partial');  // part of it
$wallets->adjust($client, -5, 'Correction');    // signed staff correction
$wallets->canAfford($client, 10);
$wallets->setLowBalanceThreshold($client, 50);
```

## Safety

- **Locking.** Every write runs in a transaction and takes a row lock on the wallet, so concurrent debits can never overspend.
- **Idempotency.** Pass a key (a request id, a message id, a payment id). A repeated key returns the original ledger row and changes nothing, so a retried job or a webhook delivered twice cannot double-charge or double-credit. Keys are unique per wallet.
- **Append-only.** `WalletTransaction` rows cannot be updated or deleted through Eloquent (`ImmutableWalletTransactionException`). A mistake is corrected with a refund or adjustment row. The balance always equals the sum of the ledger, and each row stores `balance_after`.
- **Overdraft.** Off by default. `billing.wallet.allow_negative` (with an optional `overdraft_limit`) lets debits go below zero, and one call can pass `overdraft:` to allow it for that debit only. A negative adjustment never overdraws unless you pass `allowNegative: true` (used for clawbacks).

The ledger types are `credit`, `debit`, `refund` (credits returned for a debit), `adjustment` (a signed correction or a clawback) and `expiry` (reserved; the package does not expire credits). `amount` is signed: positive adds, negative removes. `source` is a free string, with `WalletSource` naming the ones the package writes (`topup`, `usage`, `admin`, `refund`, `free_trial`); add your own (`promo`, `referral`).

## Events

All dispatched after the outermost transaction commits. An idempotent replay dispatches nothing.

- `WalletCredited($billable, $wallet, $transaction)`
- `WalletDebited($billable, $wallet, $transaction)`
- `WalletLowBalance($billable, $wallet, $threshold, $balance)`: a spend took the balance to or below the threshold. Fires once, and again only after the balance has been topped up above the threshold. The threshold is the wallet's own, else `billing.wallet.low_balance_threshold`.
- `WalletDepleted($billable, $wallet, $balance)`: a spend took the balance from positive to zero or below.

## Topping up

Define packs in config:

```php
'wallet' => [
    'packs' => [
        'starter' => ['name' => 'Starter', 'credits' => 1000, 'price' => 100000, 'currency' => 'KES'], // minor units
        'growth'  => ['name' => 'Growth',  'credits' => 10000, 'price' => 800000, 'currency' => 'KES'],
    ],
],
```

```php
$payment = app(WalletTopUpService::class)->start($client, 'starter', provider: 'mpesa', options: ['phone' => '2547...']);
```

`start()` creates a normal `Payment` tagged `type: wallet_topup` (pack and credits in its metadata) and begins collecting it through the chosen provider. The wallet is credited when the payment completes, whichever path completes it: a webhook, a re-query job, a synchronous provider. A listener on `PaymentReceived` calls `WalletTopUpService::complete()`, which credits with the idempotency key `payment:{id}`, so a webhook delivered twice credits once. A payment that is not a top-up is ignored.

With `billing.wallet.allow_custom_topup` on, `start()` also accepts explicit `credits:` and `price:` instead of a pack.

**Refunds.** A refunded top-up takes its credits back in proportion to the amount refunded (all of them for a full refund), by a refund-sourced adjustment that may leave the balance negative when the credits were already spent. It runs for a full refund reported by a webhook, a refund through `POST payments/{id}/refund`, and the host-driven `PaymentRefundReversed` event. It only takes back what has not been taken back already, so repeating it is harmless.

## REST routes

Registered with the other billing routes (so only when `billing.routes.enabled` is on; turn the wallet ones off with `billing.wallet.routes`). They use the same middleware and the same billable resolution as the rest of the API.

- `GET {prefix}/wallet`: `{balance, low_balance_threshold}`
- `GET {prefix}/wallet/transactions?type=&per_page=`: the ledger, newest first, paginated
- `GET {prefix}/wallet/packs`: the packs on offer
- `POST {prefix}/wallet/top-up`: `{pack, provider?, options?}` (or `{credits, price}` when custom top-ups are on); answers 201 with the payment

## Resolving the billable

The REST controllers and the `feature`, `plan`, `usage` and `subscribed` middleware find the billable through `Moffhub\Billing\Contracts\BillableResolver`. The default is the signed-in user when it is itself billable, else the relation in `billing.billable_relation` (none by default). When neither fits (staff acting for a client, API keys, a route-bound tenant), set `billing.billable_resolver` to your own class.

## Postpaid alongside

Nothing here changes subscriptions, invoices or `UsageService`. A billable can have a plan and a wallet, only one, or neither. An app typically picks per billable:

```php
if ($client->billing_mode === 'prepaid') {
    $client->chargeCredits($cost, key: $requestId);
} else {
    app(UsageService::class)->record($client, 'lookup', transactionId: $requestId);
}
```

## Configuration

`billing.wallet`: `allow_negative`, `overdraft_limit`, `low_balance_threshold`, `packs`, `allow_custom_topup`, `routes`. Tables are `billing_wallets` and `billing_wallet_transactions` (names in `billing.tables`). Run `php artisan vendor:publish --tag=billing-migrations` (it only copies the migrations you do not have yet) and migrate.
