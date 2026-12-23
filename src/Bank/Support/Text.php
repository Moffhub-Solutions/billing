<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Support;

/**
 * Text that has to survive a bank's message validation.
 *
 * Kenyan host-to-host channels, like most ISO 20022 implementations that grew
 * out of SWIFT, accept the SWIFT "x" character set in free text: letters,
 * digits, space and / - ? : ( ) . , ' +. Anything else is replaced with a space
 * rather than risk the whole file being rejected.
 */
final class Text
{
    public static function swift(string $text, int $max): string
    {
        $clean = (string) preg_replace("/[^A-Za-z0-9\\/\\-?:().,'+ ]/", ' ', $text);
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

        return mb_substr($clean, 0, $max);
    }

    /**
     * A reference as a person types it, in the form it is compared in:
     * uppercase, with every space removed. The same rule the backbone applies
     * to an M-Pesa account number.
     */
    public static function reference(string $reference): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $reference));
    }

    public static function nonEmpty(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
