<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** The bank refused or returned an instruction (pain.002 RJCT/CANC, a returned camt.054 debit, or a 4xx at send). */
final class BankInstructionFailed
{
    use Dispatchable;

    public function __construct(
        public readonly string $linkId,
        public readonly string $reference,
        public readonly ?string $reason,
        public readonly string $source = 'send',
    ) {}
}
