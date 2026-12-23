<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Health;

final readonly class HealthCheckResult
{
    public const string PASS = 'pass';

    public const string FAIL = 'fail';

    public const string SKIP = 'skip';

    public function __construct(
        public string $name,
        public string $status,
        public string $detail,
        public float $milliseconds = 0.0,
    ) {}

    /**
     * @return array{name: string, status: string, detail: string, milliseconds: float}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'status' => $this->status, 'detail' => $this->detail, 'milliseconds' => round($this->milliseconds, 1)];
    }
}
