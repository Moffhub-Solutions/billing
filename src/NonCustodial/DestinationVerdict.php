<?php

declare(strict_types=1);

namespace Moffhub\Billing\NonCustodial;

/** The result of checking one settlement destination: pass, warn or fail, with the reason. */
final readonly class DestinationVerdict
{
    public const string PASS = 'pass';

    public const string WARN = 'warn';

    public const string FAIL = 'fail';

    public function __construct(
        public string $status,
        public string $reason,
        public AccountOwner $owner,
        public bool $undeclared = false,
    ) {}

    public function passed(): bool
    {
        return $this->status === self::PASS;
    }

    public function failed(): bool
    {
        return $this->status === self::FAIL;
    }

    /** @return array{status: string, reason: string, owner: string} */
    public function toArray(): array
    {
        return ['status' => $this->status, 'reason' => $this->reason, 'owner' => $this->owner->value];
    }
}
