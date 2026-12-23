# Non-custodial by design

This package is designed so that the platform does not hold funds. Money settles straight into accounts the merchant (the county, the biller) owns: its own paybill or till, its own bank account, its own gateway merchant account. The package records, routes, reconciles and instructs. It never pools money in an account owned by the platform operator (PayOrchestra or Moffhub). A county or bidder should get its own legal opinion on licensing; this document is a technical statement, not legal advice.

## Where money settles

| Flow | Receiving account | Credentials used |
|---|---|---|
| M-Pesa STK and C2B | The shortcode in `billing.providers.mpesa` (the merchant's paybill or till) | The merchant's Daraja app and passkey |
| Paystack, Flutterwave, Pesapal, Airtel, KCB, Jenga, Co-op, Stanbic, NCBA, IntaSend | The merchant account of the configured keys (the provider settles to the merchant's bank) | The merchant's own API keys |
| eCitizen / Pesaflow, UnionPay, Equitel, CBK gateway | The merchant's settlement account at the aggregator or acquirer | The merchant's own consumer key and secret |
| Bank host-to-host (`Moffhub\Billing\Bank`) | The linked account (a county bank account) | The county's certificates and mandate; only the configured account is debited |
| Manual provider | Recorded cash, cheque or slip; banked by the merchant | None |
| Refunds | The gateway reverses against the same merchant account that received the payment (`PaymentProviderInterface::refund` uses the same credentials as the charge). `RefundReverser` only posts the ledger reversal | The merchant's own keys |

The wallet in `docs/WALLET_AND_BILLING_MODES.md` is a closed-loop ledger over a prepayment of service fees that the merchant pays to the operator for the service. It is not a pool of collected revenue and it cannot be cashed out.

## The guard

`Moffhub\Billing\NonCustodial\DestinationGuard` checks a destination:

| Owner | Result |
|---|---|
| `county` | pass |
| `demo` | pass outside production, fail in production |
| `platform` | always fail |
| `unknown` or empty | warn outside production, fail in production |

Paystack (and every gateway) is the merchant's own account: its own keys, settling to its own bank, per county or organisation. The merchant may add its own subaccount or `split_code`; there is never a platform-held master account or balance. Moffhub's own Paystack account is for tests and sandbox only: `assessProvider('paystack', ...)` passes an owner of `platform` only with a test key (`sk_test_`) outside production, and fails a Moffhub-owned live config.

Any destination whose identifier (account number, shortcode, till) or holder name appears in `billing.non_custodial.platform_identifiers` (`BILLING_PLATFORM_IDENTIFIERS`, comma separated, case, spaces and dashes ignored) also fails.

- `assess()` returns a `DestinationVerdict` (status, reason, owner). Use it for health checks and status pages.
- `assertAllowed()` throws `PlatformAccountException` on a fail unless `billing.non_custodial.enforce` is false.
- `assessProvider($name, $config)` reads `owner`, `account_holder` and `shortcode`, `till_number`, `account_number` or `merchant_code` from a provider config block.
- `BankLinkRegistry::add()` refuses a link marked `owner => platform`, or whose account matches a platform identifier, or a demo owner in production. A link with no declared owner is allowed so existing links keep working; report it as unconfirmed.

## What this does not claim

- It does not prove who owns an account at a bank. The owner is declared by the county; the bank statement is the evidence.
- It does not say that no licence is needed for any party. Get a legal opinion.
- Providers (Safaricom, Paystack, banks) hold money in their own licensed systems on the way to the merchant. That is the provider's custody, under the merchant's contract with it.
