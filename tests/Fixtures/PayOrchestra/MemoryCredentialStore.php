<?php

declare(strict_types=1);

namespace Moffhub\Billing\Tests\Fixtures\PayOrchestra;

use Moffhub\Billing\Contracts\PayOrchestraCredentialStore;
use Moffhub\Billing\Support\PayOrchestra\PayOrchestraCredentials;

final class MemoryCredentialStore implements PayOrchestraCredentialStore
{
    public ?PayOrchestraCredentials $stored = null;

    public int $saves = 0;

    public function save(PayOrchestraCredentials $credentials): void
    {
        $this->stored = $credentials;
        $this->saves++;
        config(['billing.providers.payorchestra.api_key' => $credentials->apiKey]);
    }

    public function forget(): void
    {
        $this->stored = null;
    }

    public function current(): ?PayOrchestraCredentials
    {
        return $this->stored;
    }
}
