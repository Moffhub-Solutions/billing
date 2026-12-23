<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Money arrived that nothing of ours asked for (a camt.054 credit). The host
 * files it under `reference`, the bill reference the payer typed.
 */
final class BankCreditReceived
{
    use Dispatchable;

    /**
     * @param  array<string, string|null>  $credit
     */
    public function __construct(
        public readonly string $linkId,
        public readonly string $reference,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly array $credit,
    ) {}
}
