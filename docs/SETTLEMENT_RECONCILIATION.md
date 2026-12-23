# Settlement reconciliation

Reconcile an aggregator's settlement (eCitizen / Pesaflow) against your own payments, net of the convenience fee, and match treasury sweeps against statement lines. Settlement files and sweeps describe money moving between the merchant's own accounts and the aggregator's settlement to the merchant; nothing here is a balance held by the platform (see [NON_CUSTODIAL.md](NON_CUSTODIAL.md)). Everything here is pure: it reads value objects and returns results; your app persists them. Amounts are minor units (cents).

## Settlement files

`Moffhub\Billing\Settlement\SettlementParser::parse($content, $batchRef = null, $date = null)` reads CSV (header row, any column order: `payment_reference`, `invoice_number`, `client_invoice_ref`, `payment_date`, `gross_amount`, `convenience_fee`, `net_amount`, `settlement_batch`, `settlement_date`) or JSON (`batch_ref`, `settlement_date`, `net_total`, `lines[]`). Net defaults to gross less fee. A bad file throws `SettlementException`.

The layout is assumed: the Pesaflow Integration Specification v1.5.0 has no settlement format and the draft eCitizen Regulations 2026 only require fees to be disclosed. `SettlementParser` is the one class to change when Pesaflow publishes it.

## Reconciling

Implement `Contracts\SettlementLedger` (`findPayment($paymentReference, $invoiceNumber): ?MatchedPayment`, `alreadySettled(...)`), then:

```php
$result = (new SettlementReconciler)->reconcile($file, $ledger);
$result->reconciled();          // no differences
$result->lines;                 // ReconciledLine rows, kind payment or fee
$result->toArray();             // printable report data
```

Each payment line gets a `LineStatus`: `matched`, `unmatched`, `amount_mismatch`, `net_mismatch`, `fee_out_of_range`, `duplicate`. The fee is its own `fee` line (negative net) so you post it as an expense or fee line, not as lost revenue. A declared batch net that disagrees with the lines counts as a difference. Config `billing.settlement`: `fee_min` (5), `fee_max` (100), `tolerance` (0), major units.

## TSA and CRF sweeps

`Monitoring\AccountRole` (collection, crf, tsa, other) types an account; "tsa" is a sub-account in the Treasury Single Account at the CBK. `Settlement\SweepMatcher::match(Sweep, targetLines, sourceLines, asOf, windowDays = 3, overdueDays = 2)` matches a sweep with a credit on the target account (by reference, else same amount inside the window and not already claimed) and returns matched, difference, missing or pending. `summarise()` gives the report totals. Statement parsing (MT940, CAMT.053) is in `Bank\Statements`.
