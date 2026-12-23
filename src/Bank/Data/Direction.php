<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Data;

/**
 * Which way money moved on the account the driver watches.
 */
enum Direction: string
{
    /** Money into the account (CRDT in ISO 20022, C in MT940). */
    case Credit = 'credit';

    /** Money out of the account (DBIT in ISO 20022, D in MT940). */
    case Debit = 'debit';

    public function label(): string
    {
        return match ($this) {
            self::Credit => 'Credit',
            self::Debit => 'Debit',
        };
    }

    public static function fromIso(string $indicator): ?self
    {
        return match (strtoupper(trim($indicator))) {
            'CRDT' => self::Credit,
            'DBIT' => self::Debit,
            default => null,
        };
    }
}
