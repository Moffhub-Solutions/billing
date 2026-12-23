<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Statements\Parsers;

/**
 * Turns the many ways banks write money ("1,234.50", "1234,50" in SWIFT,
 * "(500.00)", "-500") into a positive two-decimal string plus a sign.
 */
final class Amount
{
    /**
     * @return array{0: string, 1: bool} [absolute amount, is negative]
     */
    public static function parse(string $value, bool $commaIsDecimal = false): array
    {
        $value = trim($value);
        $negative = str_starts_with($value, '-') || (str_starts_with($value, '(') && str_ends_with($value, ')'));
        $value = trim($value, " -()+\t");
        $value = preg_replace('/[^0-9.,]/', '', $value) ?? '';

        if ($commaIsDecimal) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        } else {
            $value = str_replace(',', '', $value);
        }

        if ($value === '' || ! is_numeric($value)) {
            return ['0.00', false];
        }

        return [number_format((float) $value, 2, '.', ''), $negative];
    }
}
