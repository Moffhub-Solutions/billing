<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

/** Result of probing the bank channel. status: healthy, unknown (not probed) or down. */
final readonly class ChannelHealth
{
    public function __construct(
        public string $status,
        public ?string $message = null,
        public ?float $latencyMs = null,
    ) {}
}
