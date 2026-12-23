<?php

declare(strict_types=1);

namespace Moffhub\Billing\Monitoring;

/**
 * What one collection account received and moved out, as the host reads it
 * from statements and settlement instructions. Amounts are minor units.
 */
final readonly class AccountMovements
{
    /**
     * @param  list<array{0: string, 1: int}>  $credits  [value date Y-m-d, amount] in any order
     * @param  int  $moved  total moved to the CRF or TSA account
     */
    public function __construct(
        public string $accountId,
        public string $name,
        public string $accountNumber,
        public array $credits,
        public int $moved,
        public ?string $lastTransferDate = null,
    ) {}
}
