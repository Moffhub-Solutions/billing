<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

/**
 * One credit transfer to send in a pain.001: the debtor is the installation's
 * own account, everything here is about the payment and the creditor.
 *
 * `endToEndId` travels unchanged to the creditor's bank and comes back in the
 * pain.002 status report and in camt.054 debit notifications, so it is how a
 * report finds its payout. Amounts are in minor units.
 */
final readonly class TransferInstruction
{
    public function __construct(
        public string $messageId,
        public string $paymentInformationId,
        public string $endToEndId,
        public int $amount,
        public string $currency,
        public Rail $rail,
        public string $creditorName,
        public string $creditorAccount,
        public ?string $creditorBankCode,
        public ?string $creditorBic,
        public string $remittance,
        public string $executionDate,
        public bool $creditorIsPhone = false,
    ) {}
}
