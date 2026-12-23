# Bank host-to-host (ISO 20022)

`Moffhub\Billing\Bank` sends payments from a county's account at a bank and reads what comes back, over the
bank's host-to-host channel. Added in v0.2.0.

## Why it lives here, and what stays in PayOrchestra

This is the canonical home of the ISO 20022 code. PayOrchestra's `bank-settlement` connector (in the
PayOrchestra repo) stays there: it installs from released tags and its own connector-sdk, so it cannot require
unreleased package code. After v0.2.0 is released the connector is to depend on `Moffhub\Billing\Bank` and shrink
to a thin adapter from the MPS spec types to `BankHostToHost`. The code and fixtures here are a port of the
connector with the same behaviour (see the tests, which are its tests rebuilt on `BankInstruction`).

## Pieces

| Piece | Class |
|---|---|
| Contract | `Contracts\BankHostToHost` (disburse, handleNotification, readStatement, fetchStatement, channelHealth, describe), `Contracts\BankTransport` |
| Driver | `Iso20022Bank` (bank profile, rails, pain.001 out, pain.002 and camt.054 in, camt.053 or MT940 statements) |
| Messages | `Iso20022\Pain001Builder` (.03 and .09), `Pain002Parser`, `CamtParser` (camt.053 .02 to .08, camt.054), `Mt940\Mt940Parser` |
| Rails | `Data\Rail`: RTGS (from the threshold, default KES 1,000,000), EFT, PesaLink (to a phone, up to KES 999,999), internal (same bank) |
| Transports | `Transport\HttpsTransport` (mutual TLS, https only, one host, no redirects), `SftpTransport` + `SftpClient`, `MqTransport` + `MessageQueueClient` |
| Signing and encryption | `Security\MessageSigner` (`HmacMessageSigner`, `RsaMessageSigner`), `MessageEncryptor` (`CallableEncryptor` for PGP or CMS), `Transport\SecuredTransport` |
| Sandbox bank | `Transport\SandboxBank`, `SandboxSftpClient`, `SandboxMessageQueue`, `SandboxMessages` |
| Links | `Links\BankLink`, `BankLinkRegistry` (max 24, no duplicate account) |
| Entry point | `BankManager` (link, disburse, receive, statement, healthCheck, healthCheckAll) |
| Health check | `Health\ConnectionHealthCheck` -> `HealthReport` (`toText()`, `toHtml()`, `toArray()`) |
| Statements | `Statements\StatementReader` (MT940, CAMT.053, CSV, detected), `Data\Statement::toReconciliation()` |
| Events | `BankInstructionSettled`, `BankInstructionFailed`, `BankInstructionPending`, `BankCreditReceived` |

## Use

```php
$bank = app(\Moffhub\Billing\Bank\BankManager::class);

$bank->link(new BankLink('kcb-main', 'KCB main collection', [
    'bank_name' => 'kcb', 'environment' => 'sandbox', 'account_number' => '1100223344',
    'webhook_secret' => env('KCB_WEBHOOK_SECRET'),
]));

$result = $bank->disburse('kcb-main', new BankInstruction(
    reference: $payoutLineUuid, amountMinor: 5_000_000, currency: 'KES',
    recipientIdentifier: '0712345678', recipientName: 'Partner', reason: 'Commission',
    metadata: ['destination_type' => 'mobile_wallet'],
)); // PesaLink to the phone

// In the bank webhook route (verifies the signature over the exact bytes):
$notification = $bank->receive('kcb-main', $request->headers->all(), $request->getContent());

$report = $bank->healthCheck('kcb-main');   // pass or fail, printable
echo $report->toHtml();
```

Links can also come from `config('billing.bank.links')` (`id => settings`).

## Outcomes and events

* `disburse()` returns completed, failed or pending. An answer of 409, 5xx or a timeout throws
  `BankTransportException`: the outcome is **unknown**. The manager dispatches `BankInstructionPending(unknown: true)`
  and rethrows; never record it as failed and never resend under a new reference. Message ids derive from the
  reference, so a retry with the same reference is refused by the bank's duplicate check.
* A refusal before sending (bad destination, USD, PesaLink over the limit, unknown bank) throws `BankException`:
  nothing left, the host may release the instruction.
* `receive()` verifies HMAC or RSA over the raw body first (`BankSignatureException` otherwise), then dispatches
  Settled, Failed or Pending for pain.002 and camt.054 debits or returns, and `BankCreditReceived` for a camt.054
  credit (money in that nothing of ours asked for; `reference` is the bill reference the payer typed).

## Connection health check

Three checks: channel reachable, statement fetched and parsed, and (sandbox only) a KES 1.00 pain.001 round trip
to a pain.002 ACSC. A live link is never sent a payment by the check; its proof is the authenticated probe
(`health_path`) plus the statement fetch. The report passes only when nothing failed.

## Settings

`BankConfig::from` reads: `bank_name` (`generic_iso20022`, `kcb`, `equity`, `coop`, `ncba`), `environment`
(`sandbox`, `production`), `account_number`, `account_name`, `bank_code`, `bic`, `transport` (`https`, `sftp`,
`mq`), `base_url`, `client_certificate`, `client_key`, `ca_bundle`, `signing_key`, `bank_certificate`,
`webhook_secret`, `webhook_signature_scheme`, `webhook_signature_header`, `pain_version`, `payments_path`,
`statements_path`, `health_path`, `token_path`, `api_key`, `api_secret`, `rtgs_threshold`, `low_value_rail`,
`pesalink_enabled`, `reference_pattern`, `certification_reference`, SFTP and MQ names. Production refuses to start
without mutual TLS material (https) and the bank's `certification_reference`.

## What is real and what is not

* Sandbox: complete and tested. Cents choose the outcome (`.99` rejects with AC04, `.13` holds as pending).
* Bank profiles for KCB, Equity, Co-op and NCBA are assumptions from public API docs, not from signed-off
  host-to-host specifications. No bank has run the test cycle.
* SFTP and MQ: no SSH or MQ library is installed. In production they fail closed until the host binds a
  `SftpClient` or `MessageQueueClient`; file and queue names are assumptions to align with each bank.
* PGP or CMS encryption: a hook (`MessageEncryptor`) only.

Sources: ISO 20022 message definitions (iso20022.org), CBK KEPSS (RTGS), KBA EFT ceiling, IPSL PesaLink limits.
