<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

/**
 * A verified, parsed bank push: a pain.002 status report about one of our
 * transfers, a camt.054 debit/return about a payout, or a camt.054 credit (money
 * in that nothing of ours asked for, in which case `unsolicitedCredit` holds
 * the payer's details and `reference` is the bill reference the payer typed).
 */
final readonly class BankNotification
{
    public const string PAIN002 = 'pain.002';

    public const string CAMT054 = 'camt.054';

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string|null>|null  $unsolicitedCredit
     */
    public function __construct(
        public string $kind,
        public string $reference,
        public ?string $bankReference,
        public string $status,
        public int $amountMinor = 0,
        public string $currency = 'KES',
        public ?string $failureReason = null,
        public array $payload = [],
        public ?array $unsolicitedCredit = null,
    ) {}

    public function isUnsolicitedCredit(): bool
    {
        return $this->unsolicitedCredit !== null;
    }
}
