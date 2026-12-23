<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

/**
 * A payment to send from the county's account: what a host app asks for. The
 * `reference` is the host's own stable id for the payment (a payout batch
 * line, a UUID); the driver derives the ISO 20022 message and end-to-end ids
 * from it, so a retry carries the same ids and the bank's duplicate check
 * refuses it. Amounts are in minor units (KES cents).
 *
 * Recognised metadata keys: `destination_type` ("mobile_wallet" for a phone),
 * `bank_code`, `destination_provider` (kcb, equity, co-op, ncba, a two digit
 * KBA code or a five digit sort code), `bic`, `rail` (rtgs, eft, pesalink,
 * internal) to ask for a rail the amount and bank allow.
 */
final readonly class BankInstruction
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $reference,
        public int $amountMinor,
        public string $currency,
        public string $recipientIdentifier,
        public ?string $recipientName = null,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
