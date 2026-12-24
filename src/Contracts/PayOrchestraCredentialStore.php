<?php

declare(strict_types=1);

namespace Moffhub\Billing\Contracts;

use Moffhub\Billing\Support\PayOrchestra\PayOrchestraCredentials;

/**
 * Where this app keeps the PayOrchestra credentials a one-click connect hands over. The default writes the
 * app's .env; an app that keeps secrets in its own encrypted settings binds its own class through
 * `billing.payorchestra.credential_store`.
 */
interface PayOrchestraCredentialStore
{
    /**
     * Persist the credentials AND make them effective for the current process (set the
     * `billing.providers.payorchestra.*` config and forget cached drivers), because the connector confirms
     * the connection straight after saving.
     */
    public function save(PayOrchestraCredentials $credentials): void;

    /** Remove the stored credentials and clear them from the current process. */
    public function forget(): void;

    /** The credentials in effect, or null when none are set. */
    public function current(): ?PayOrchestraCredentials;
}
