<?php

declare(strict_types=1);

namespace Moffhub\Billing\Support\PayOrchestra;

use SensitiveParameter;

/** What the backbone hands over once in exchange for a connect code. Secrets are masked in any dump. */
final readonly class PayOrchestraCredentials
{
    public function __construct(
        #[SensitiveParameter] public string $apiKey,
        #[SensitiveParameter] public string $webhookSecret,
        public string $orgId,
        public string $baseUrl,
        public string $serviceSlug = '',
        public string $serviceName = '',
        public string $referencePrefix = '',
        public bool $enabled = true,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'apiKey' => '***',
            'webhookSecret' => '***',
            'orgId' => $this->orgId,
            'baseUrl' => $this->baseUrl,
            'serviceSlug' => $this->serviceSlug,
            'serviceName' => $this->serviceName,
            'referencePrefix' => $this->referencePrefix,
            'enabled' => $this->enabled,
        ];
    }

    public function __toString(): string
    {
        return 'PayOrchestraCredentials(org '.$this->orgId.', '.$this->baseUrl.', secrets hidden)';
    }
}
