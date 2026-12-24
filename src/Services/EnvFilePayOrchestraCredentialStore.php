<?php

declare(strict_types=1);

namespace Moffhub\Billing\Services;

use Moffhub\Billing\Contracts\PayOrchestraCredentialStore;
use Moffhub\Billing\Exceptions\PayOrchestraConnectException;
use Moffhub\Billing\PaymentManager;
use Moffhub\Billing\Support\PayOrchestra\PayOrchestraCredentials;

/**
 * Keeps the credentials in the app's .env (PAYORCHESTRA_URL, _API_KEY, _WEBHOOK_SECRET, _ORG_ID) and applies
 * them to the running process. The edit is atomic (temp file beside it, then rename), keeps every other line
 * and the file mode, and refuses when the file cannot be written. With a cached config (`config:cache`) the
 * new values apply after the next `config:cache`.
 */
final class EnvFilePayOrchestraCredentialStore implements PayOrchestraCredentialStore
{
    private const array KEYS = [
        'PAYORCHESTRA_URL' => 'base_url',
        'PAYORCHESTRA_API_KEY' => 'api_key',
        'PAYORCHESTRA_WEBHOOK_SECRET' => 'webhook_secret',
        'PAYORCHESTRA_ORG_ID' => 'org_id',
    ];

    private const string DEFAULT_URL = 'https://backbone.payorchestra.com';

    public function __construct(private readonly ?string $path = null) {}

    public function save(PayOrchestraCredentials $credentials): void
    {
        $values = [
            'PAYORCHESTRA_URL' => $credentials->baseUrl,
            'PAYORCHESTRA_API_KEY' => $credentials->apiKey,
            'PAYORCHESTRA_WEBHOOK_SECRET' => $credentials->webhookSecret,
            'PAYORCHESTRA_ORG_ID' => $credentials->orgId,
        ];

        $this->edit($values, []);

        $this->apply([
            'base_url' => $credentials->baseUrl,
            'api_key' => $credentials->apiKey,
            'webhook_secret' => $credentials->webhookSecret,
            'org_id' => $credentials->orgId,
        ]);
    }

    public function forget(): void
    {
        $this->edit([], array_keys(self::KEYS));

        $this->apply([
            'base_url' => self::DEFAULT_URL,
            'api_key' => null,
            'webhook_secret' => null,
            'org_id' => null,
        ]);
    }

    public function current(): ?PayOrchestraCredentials
    {
        $apiKey = $this->text('api_key');

        if ($apiKey === '') {
            return null;
        }

        return new PayOrchestraCredentials(
            apiKey: $apiKey,
            webhookSecret: $this->text('webhook_secret'),
            orgId: $this->text('org_id'),
            baseUrl: $this->text('base_url') ?: self::DEFAULT_URL,
        );
    }

    private function text(string $key): string
    {
        $value = config('billing.providers.payorchestra.'.$key);

        return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function apply(array $values): void
    {
        foreach ($values as $key => $value) {
            config(['billing.providers.payorchestra.'.$key => $value]);
        }

        if (app()->bound(PaymentManager::class)) {
            app(PaymentManager::class)->forgetDrivers();
        }
    }

    /**
     * @param  array<string, string>  $set
     * @param  list<string>  $remove
     */
    private function edit(array $set, array $remove): void
    {
        $target = $this->path ?? app()->environmentFilePath();

        if (! is_file($target) || ! is_writable($target) || ! is_writable(dirname($target))) {
            throw PayOrchestraConnectException::storeFailed('The .env file is missing or not writable, so the credentials could not be saved. Fix its permissions or bind your own credential store (billing.payorchestra.credential_store).');
        }

        $contents = file_get_contents($target);

        if ($contents === false) {
            throw PayOrchestraConnectException::storeFailed('The .env file could not be read.');
        }

        $lines = explode("\n", $contents);
        $written = [];
        $out = [];

        foreach ($lines as $line) {
            $name = $this->keyOf($line);

            if ($name !== null && in_array($name, $remove, true)) {
                continue;
            }

            if ($name !== null && array_key_exists($name, $set)) {
                if (isset($written[$name])) {
                    continue;
                }

                $out[] = $name.'='.$this->quote($set[$name]);
                $written[$name] = true;

                continue;
            }

            $out[] = $line;
        }

        $new = implode("\n", $out);

        foreach ($set as $name => $value) {
            if (! isset($written[$name])) {
                $new .= ($new === '' || str_ends_with($new, "\n") ? '' : "\n").$name.'='.$this->quote($value)."\n";
            }
        }

        $this->writeAtomically($target, $new);
    }

    private function keyOf(string $line): ?string
    {
        if (preg_match('/^\s*(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=/', $line, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    private function quote(string $value): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw PayOrchestraConnectException::storeFailed('A credential contained control characters and was not saved.');
        }

        if (preg_match('/^[A-Za-z0-9_.+\/=:@-]*$/', $value) === 1) {
            return $value;
        }

        return '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
    }

    private function writeAtomically(string $target, string $contents): void
    {
        $temp = tempnam(dirname($target), '.env.tmp');

        if ($temp === false) {
            throw PayOrchestraConnectException::storeFailed('Cannot create a temporary file next to the .env file.');
        }

        try {
            if (file_put_contents($temp, $contents) === false) {
                throw PayOrchestraConnectException::storeFailed('Cannot write the temporary .env file.');
            }

            chmod($temp, (fileperms($target) ?: 0600) & 0777);

            $owner = fileowner($target);
            $group = filegroup($target);

            if ($owner !== false && $owner !== fileowner($temp)) {
                @chown($temp, $owner);
            }

            if ($group !== false && $group !== filegroup($temp)) {
                @chgrp($temp, $group);
            }

            if (! @rename($temp, $target)) {
                throw PayOrchestraConnectException::storeFailed('Cannot replace the .env file (is it a mounted file?). Bind your own credential store.');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}
