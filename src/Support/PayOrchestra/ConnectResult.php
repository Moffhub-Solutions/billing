<?php

declare(strict_types=1);

namespace Moffhub\Billing\Support\PayOrchestra;

/** The outcome of a connect or ping. Carries no code, key or secret. */
final readonly class ConnectResult
{
    public function __construct(
        public bool $connected,
        public bool $delivered,
        public ?int $httpStatus,
        public string $message,
        public ?string $serviceSlug = null,
        public ?string $serviceName = null,
        public ?string $referencePrefix = null,
        public bool $enabled = true,
    ) {}
}
