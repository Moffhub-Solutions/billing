<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Support;

use InvalidArgumentException;

/**
 * Money as banks write it (decimal text) and as PayOrchestra keeps it (integer
 * minor units). Never through a float: 0.1 + 0.2 is not a figure a ledger
 * may carry.
 */
final class Amounts
{
    /**
     * "1250.50", "1,250.50", "1250,5" (MT940 uses a comma for the decimal
     * mark) and "1250" to minor units of a two decimal currency.
     */
    public static function toMinor(string $text): int
    {
        $text = trim($text);

        if ($text === '') {
            throw new InvalidArgumentException('An amount is empty.');
        }

        // MT940: one comma and no dot is the decimal mark ("1250,50").
        if (substr_count($text, ',') === 1 && ! str_contains($text, '.') && preg_match('/,\d{0,2}$/', $text) === 1) {
            $text = str_replace(',', '.', $text);
        } else {
            // Otherwise commas are thousands separators.
            $text = str_replace(',', '', $text);
        }

        if (preg_match('/^(\d+)(?:\.(\d{0,2}))?$/', $text, $parts) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not an amount with at most two decimals.', $text));
        }

        $whole = ltrim($parts[1], '0');
        $fraction = str_pad($parts[2] ?? '', 2, '0');

        if (strlen($whole) > 15) {
            throw new InvalidArgumentException('An amount is too large.');
        }

        return ((int) ($whole === '' ? '0' : $whole)) * 100 + (int) $fraction;
    }

    /**
     * Minor units to the decimal text ISO 20022 expects ("1250.50").
     */
    public static function toDecimal(int $minor): string
    {
        if ($minor < 0) {
            throw new InvalidArgumentException('A transfer amount cannot be negative.');
        }

        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
