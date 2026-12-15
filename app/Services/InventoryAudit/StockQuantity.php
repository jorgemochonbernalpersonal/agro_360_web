<?php

namespace App\Services\InventoryAudit;

/**
 * Exact decimal handling: quantities travel as integer thousandths of a kilogram
 * so that no floating point rounding can create or hide a difference.
 */
final class StockQuantity
{
    public static function milli(string|int|float|null $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $text = is_float($value) ? number_format($value, 3, '.', '') : (string) $value;
        $negative = str_starts_with($text, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($text, '+-'), 2), 2, '');
        $milli = ((int) $whole) * 1000 + (int) str_pad(substr($fraction, 0, 3), 3, '0');

        return $negative ? -$milli : $milli;
    }

    public static function kg(int $milli): string
    {
        $sign = $milli < 0 ? '-' : '';
        $abs = abs($milli);

        return sprintf('%s%d.%03d', $sign, intdiv($abs, 1000), $abs % 1000);
    }
}
