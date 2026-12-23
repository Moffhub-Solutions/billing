<?php

declare(strict_types=1);

namespace Moffhub\Billing\NonCustodial;

/**
 * Who owns the account a payment settles into.
 *
 * `county` (the merchant that owns the revenue) is the normal case. `demo` is
 * for sandbox and demo set-ups and is refused in production. `platform` means
 * an account owned by the platform operator (PayOrchestra or Moffhub) and is
 * always refused: the platform is designed not to hold funds. `unknown` means
 * nobody has said.
 */
enum AccountOwner: string
{
    case County = 'county';
    case Demo = 'demo';
    case Platform = 'platform';
    case Unknown = 'unknown';

    public static function fromString(?string $value): self
    {
        return self::tryFrom(strtolower(trim((string) $value))) ?? self::Unknown;
    }
}
