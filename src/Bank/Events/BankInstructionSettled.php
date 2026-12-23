<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The bank confirmed an instruction (pain.002 ACSC/ACCC, or a booked camt.054
 * debit). `source` is "send" (the answer to disburse()) or "notification".
 */
final class BankInstructionSettled
{
    use Dispatchable;

    public function __construct(
        public readonly string $linkId,
        public readonly string $reference,
        public readonly ?string $bankReference,
        public readonly string $source = 'send',
    ) {}
}
