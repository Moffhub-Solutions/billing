# Commit plan: moffhub/billing v0.2.0 work

Branch: develop (latest tag v0.1.5). Everything is staged (`git add -A`). Nothing is committed. The
Co-Authored-By trailer is added by the owner's tooling. Use `git reset -q -- <paths>` style unstaging
per batch if you want separate commits, or `git commit <paths>` per batch.

Gates run on this tree: Pint pass, PHPStan level 9 no errors, PHPUnit `CACHE_STORE=array`: 1066 tests, 3293 assertions, OK with 31 notices.
Before tagging, change the first CHANGELOG heading from `v0.2.0 (unreleased, ...)` to a dated heading.

## Batches (in order)

1. Non-custodial guard
   - `src/NonCustodial/**`, `docs/NON_CUSTODIAL.md`, `tests/Unit/NonCustodial/**`, billing config block in `src/Config/billing.php`
   - `feat(non-custodial): refuse platform-owned destinations and live Moffhub-owned provider config`
2. Kenya rail providers and the Airtel refund fix
   - `src/Providers/**`, `docs/providers/**`, `docs/PROVIDERS.md`, `src/Http/Controllers/WebhookController.php`, `src/PaymentManager.php`, `tests/Unit/*Provider*Test.php`, `tests/Unit/AirtelMoneyProviderTest.php`, `tests/Unit/PaymentManagerTest.php`, `tests/Fixtures/**`
   - `feat(providers): add Equitel, Pesaflow, UnionPay and CBK gateway with sandbox drivers; fix Airtel refund to call the refund API`
3. Bank host-to-host
   - `src/Bank/**`, `src/Events/Bank*`, `docs/BANK_HOST_TO_HOST.md`, `tests/**/Bank/**`
   - `feat(bank): ISO 20022 host-to-host, MT940, transports, bank links and health check`
4. Settlement, monitoring and refund reversal
   - `src/Settlement/**`, `src/Monitoring/**`, `src/Refunds/**`, `src/Contracts/**`, matching docs and tests
   - `feat(finance): settlement reconciliation, transfer timeliness monitor and refund reversal`
5. Geo fields
   - `src/Geo/**`, `src/Database/**` (migration `2026_12_03_000001`), `src/Models/Payment.php`, `docs/GEO_FIELDS.md`
   - `feat(geo): capture lat, lng, accuracy and device id on payments`
6. Service provider wiring and config (touches every batch above, commit last of the code)
   - `src/BillingServiceProvider.php`, `src/Config/billing.php`, `src/Exceptions/**`
   - `chore(billing): register new services, routes and config`
7. Docs and changelog
   - `README.md`, `CHANGELOG.md`, `docs/API.md`, `docs/ARCHITECTURE.md`, `docs/FRAUD_AND_AML.md`, `docs/MONETIZATION.md`, `docs/ROADMAP.md`, `docs/WALLET_AND_BILLING_MODES.md`, `docs/REFUND_REVERSAL.md`, `docs/SETTLEMENT_RECONCILIATION.md`, `docs/TRANSFER_MONITOR.md`
   - `docs: v0.2.0 changelog and guides`
8. This plan: `docs/COMMIT_PLAN.md` (drop it from the commit if you do not want it in the package).

Simplest alternative: one commit `feat: v0.2.0 Kenya rails, bank host-to-host, settlement, geo and non-custodial guard`.

## Second look

- `src/Config/billing.php` and `src/BillingServiceProvider.php` are shared by several batches: split by hunk (`git add -p`) or commit them in batch 6.
- Test fixtures and `sk_live_x` / `sk_live_moffhub` strings in `tests/Unit/NonCustodial/DestinationGuardTest.php` are fake test values, not credentials.
- Providers carry assumed vendor contracts (Equitel, UnionPay, Pesaflow settlement layout, bank profiles); read the docs before tagging.
- Migration `2026_12_03_000001` is dated in the future relative to today (2026-12-02), harmless but check ordering against host migrations.

## Release

See `docs/RELEASE_CHECKLIST.md` in erev-modular. Tag: `git tag -a v0.2.0 -m "moffhub/billing v0.2.0" && git push origin develop v0.2.0`.
