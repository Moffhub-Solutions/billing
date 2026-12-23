<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Banks;

/**
 * What differs between banks' host-to-host channels, as defaults an
 * installation can override key by key.
 *
 * `documented` is false for every profile shipped today: a bank hands over its
 * host-to-host specification at onboarding, under its own terms, and none has
 * been through the test cycle yet. `source` says where each default came from,
 * so the onboarding engineer knows what to confirm (see docs/county-banking.md).
 */
final readonly class BankProfile
{
    /**
     * @param  list<string>  $aliases  names a payout destination may use for this bank
     */
    public function __construct(
        public string $key,
        public string $name,
        public ?string $clearingCode,
        public ?string $bic,
        public string $painVersion,
        public string $inboundScheme,
        public string $inboundSignatureHeader,
        public string $outboundSignatureHeader,
        public bool $pesaLink,
        public string $paymentsPath,
        public string $statementsPath,
        public ?string $tokenPath,
        public bool $documented,
        public string $source,
        public array $aliases = [],
    ) {}
}
