<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Transport;

final readonly class TransportResponse
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public int $status,
        public string $body,
        public array $headers = [],
    ) {}

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
