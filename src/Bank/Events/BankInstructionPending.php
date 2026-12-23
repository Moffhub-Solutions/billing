<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The bank holds the instruction and has not finished it (pain.002 ACTC/ACCP,
 * or no synchronous status). Also dispatched with `unknown = true` when the
 * outcome could not be learned (timeout, 5xx, duplicate): the host must ask
 * the bank, never resend under a new reference.
 */
final class BankInstructionPending
{
    use Dispatchable;

    public function __construct(
        public readonly string $linkId,
        public readonly string $reference,
        public readonly string $source = 'send',
        public readonly bool $unknown = false,
    ) {}
}
