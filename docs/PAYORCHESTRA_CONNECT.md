# PayOrchestra one-click connect

Connect an app to the PayOrchestra backbone with a single-use code instead of copying four keys by hand. It works from an artisan command or from the app's own admin screen, and every Moffhub product shares the same code.

## The flow

1. **On the backbone**, an admin opens the product's connect screen and issues a code (`pcn_...`). It is single use, expires, and is bound to this app's host. The console shows a link:
   `https://<your-app>/admin/settings/payments?connect=<code>&backbone=<url-encoded backbone URL>`
2. **In the app**, the code is exchanged: `POST {backbone}/api/v1/connect/exchange` with `{code, app_url, callback_url}`. The backbone answers `{"data": {api_key, webhook_secret, org_id, base_url, service: {slug, name, reference_prefix}, enabled}}`. Every refusal is one generic 422; throttling is a 429.
3. **The credentials are saved** through the credential store and made effective for the running process.
4. **The connection is confirmed**: `POST {base_url}/api/v1/client/connect/confirm` with the new key as a bearer token. The backbone sends a signed `connect.ping` to the app's webhook route and reports `{delivered, http_status, message}`. The secret is saved before this step because an unverified callback gets a 202, which the backbone counts as not delivered.

`ConnectResult::connected` is true only when the test callback was delivered. When it was not, the credentials stay saved (the code is spent) and `ping()` can be run again once the cause is fixed.

Remember: a connected product is still switched off in the backbone console until staff turn it on (`enabled` false in the result).

## Command

```bash
# Safest: the code is asked for with hidden input, so it stays out of shell history
php artisan billing:payorchestra-connect

# The whole link from the console
php artisan billing:payorchestra-connect --link="https://app.example.com/admin/settings/payments?connect=pcn_...&backbone=https%3A%2F%2Fpay.moffhubsolutions.com"

# Code plus backbone (the backbone defaults to https://<first connect host>)
php artisan billing:payorchestra-connect pcn_... --backbone=https://pay.moffhubsolutions.com

php artisan billing:payorchestra-connect --ping                 # ask for a fresh signed test callback
php artisan billing:payorchestra-connect --disconnect [--force] # remove the stored credentials
```

Exit code 0 means connected (test callback delivered), 1 means anything else. Nothing secret is printed. With no TTY the code is read from STDIN.

## From your own admin screen

```php
use Moffhub\Billing\Exceptions\PayOrchestraConnectException;
use Moffhub\Billing\Services\PayOrchestraConnector;

public function connect(Request $request, PayOrchestraConnector $connector)
{
    try {
        $result = $connector->connect($request->string('code')->toString(), $request->string('backbone')->toString());
    } catch (PayOrchestraConnectException $exception) {
        return back()->withErrors(['code' => $exception->getMessage()]); // safe to show
    }

    // $result->connected, ->delivered, ->httpStatus, ->message, ->serviceName, ->referencePrefix, ->enabled
}
```

Gate the screen behind your own permission. The connector does no authorization.

## Safety rules the connector enforces

- The backbone address must be https (plain http only for `localhost`/`127.0.0.1` while local or testing), carry no credentials, query or fragment, and its host must be in `billing.payorchestra.connect_hosts` (`PAYORCHESTRA_CONNECT_HOSTS`, comma list, default `pay.moffhubsolutions.com`).
- A host that resolves to a private or reserved address is refused (`billing.payorchestra.block_private_addresses`).
- The `base_url` the backbone returns passes the same check before the key is ever sent there.
- No redirects are followed; connect and total timeouts are 10 seconds.
- Any 4xx except 429 is one message (code invalid, expired or already used); 429, 5xx and network errors are "could not be reached, try again".
- The code, key and secret never appear in logs, exception messages or `ConnectResult`; `PayOrchestraCredentials` masks them in dumps.

## Credential stores

`Contracts\PayOrchestraCredentialStore` has three methods: `save()` (persist and make effective now), `forget()`, `current()`. The default `EnvFilePayOrchestraCredentialStore` edits `PAYORCHESTRA_URL`, `_API_KEY`, `_WEBHOOK_SECRET` and `_ORG_ID` in the `.env` atomically, keeps other lines and the file mode, and refuses when the file is not writable (a mounted file cannot be renamed over either). With `config:cache` active the web workers see the change after the next `php artisan config:cache`; the command warns about it.

Swap the store with one config line: `'payorchestra' => ['credential_store' => App\Payments\SettingsCredentialStore::class]`.

### Worked example: an app keeping the credentials in its own encrypted settings

```php
namespace App\Payments;

use App\Models\Setting;
use Moffhub\Billing\Contracts\PayOrchestraCredentialStore;
use Moffhub\Billing\PaymentManager;
use Moffhub\Billing\Support\PayOrchestra\PayOrchestraCredentials;

final class SettingsCredentialStore implements PayOrchestraCredentialStore
{
    public function save(PayOrchestraCredentials $credentials): void
    {
        // Setting casts "value" with 'encrypted', so nothing is stored in plain text.
        Setting::put('payorchestra.api_key', $credentials->apiKey);
        Setting::put('payorchestra.webhook_secret', $credentials->webhookSecret);
        Setting::put('payorchestra.org_id', $credentials->orgId);
        Setting::put('payorchestra.base_url', $credentials->baseUrl);

        $this->apply($credentials->apiKey, $credentials->webhookSecret, $credentials->orgId, $credentials->baseUrl);
    }

    public function forget(): void
    {
        Setting::forgetMany(['payorchestra.api_key', 'payorchestra.webhook_secret', 'payorchestra.org_id', 'payorchestra.base_url']);

        $this->apply(null, null, null, 'https://backbone.payorchestra.com');
    }

    public function current(): ?PayOrchestraCredentials
    {
        $apiKey = Setting::get('payorchestra.api_key');

        return $apiKey === null ? null : new PayOrchestraCredentials(
            apiKey: $apiKey,
            webhookSecret: (string) Setting::get('payorchestra.webhook_secret'),
            orgId: (string) Setting::get('payorchestra.org_id'),
            baseUrl: (string) Setting::get('payorchestra.base_url'),
        );
    }

    private function apply(?string $key, ?string $secret, ?string $org, string $url): void
    {
        config([
            'billing.providers.payorchestra.api_key' => $key,
            'billing.providers.payorchestra.webhook_secret' => $secret,
            'billing.providers.payorchestra.org_id' => $org,
            'billing.providers.payorchestra.base_url' => $url,
        ]);

        app(PaymentManager::class)->forgetDrivers(); // drop the cached driver built with the old values
    }
}
```

Also overlay the stored values onto config at boot (and before each queued job) so web requests and workers use them; the store only has to make the current process correct.
