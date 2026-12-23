<?php

declare(strict_types=1);

namespace Moffhub\Billing\Monitoring;

/**
 * What a county bank account is for. "tsa" is a sub-account held in the
 * Treasury Single Account at the Central Bank of Kenya.
 */
enum AccountRole: string
{
    case Collection = 'collection';
    case CountyRevenueFund = 'crf';
    case TreasurySingleAccount = 'tsa';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $r): string => $r->value, self::cases());
    }
}
