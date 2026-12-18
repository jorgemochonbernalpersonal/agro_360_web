<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class FixedPoint
{
    private const MAX_DIGITS = 18;

    private const OVERFLOW_CODES = [
        BillingArithmeticException::INTEGER_OVERFLOW,
        BillingArithmeticException::GROSS_OVERFLOW,
        BillingArithmeticException::LINE_LIMIT_EXCEEDED,
        BillingArithmeticException::DOCUMENT_LIMIT_EXCEEDED,
    ];

    private const DECIMAL = '/\A-?[0-9]+(\.[0-9]+)?\z/';

    public static function parse(mixed $value, int $scale, int $maxIntDigits, string $field = 'value'): int
    {
        if (is_float($value)) {
            $code = is_nan($value) || is_infinite($value)
                ? BillingArithmeticException::INVALID_NUMBER
                : BillingArithmeticException::FLOAT_NOT_ALLOWED;
            BillingArithmeticException::raise($code, $field);
        }
        if (! is_string($value) || preg_match(self::DECIMAL, $value) !== 1) {
            BillingArithmeticException::raise(BillingArithmeticException::INVALID_NUMBER, $field);
        }
        if (strlen($value) > BillingLimits::MAX_STRING_LENGTH) {
            BillingArithmeticException::raise(BillingArithmeticException::OUT_OF_RANGE, $field);
        }
        $negative = $value[0] === '-';
        $magnitude = self::magnitude(ltrim($value, '-'), $scale, $maxIntDigits, $field);

        return $negative ? -$magnitude : $magnitude;
    }

    public static function format(int $value, int $scale = BillingLimits::MONEY_SCALE): string
    {
        if ($scale < 0 || $scale > self::MAX_DIGITS) {
            BillingArithmeticException::raise(BillingArithmeticException::OUT_OF_RANGE, 'scale');
        }
        if ($value === PHP_INT_MIN) {
            BillingArithmeticException::raise(BillingArithmeticException::INTEGER_OVERFLOW, 'format');
        }
        $digits = str_pad((string) ($value < 0 ? -$value : $value), $scale + 1, '0', STR_PAD_LEFT);
        $text = $scale === 0 ? $digits : substr($digits, 0, -$scale).'.'.substr($digits, -$scale);

        return ($value < 0 ? '-' : '').$text;
    }

    public static function negateDecimalString(string $value): string
    {
        if (strlen($value) > BillingLimits::MAX_STRING_LENGTH) {
            BillingArithmeticException::raise(BillingArithmeticException::OUT_OF_RANGE, 'decimal');
        }
        if (preg_match(self::DECIMAL, $value) !== 1) {
            BillingArithmeticException::raise(BillingArithmeticException::INVALID_NUMBER, 'decimal');
        }
        if ($value[0] === '-') {
            return substr($value, 1);
        }

        return preg_match('/\A0+(\.0+)?\z/', $value) === 1 ? $value : '-'.$value;
    }

    public static function assertInt(mixed $value, string $field): int
    {
        if (! is_int($value)) {
            BillingArithmeticException::raise(BillingArithmeticException::INTEGER_OVERFLOW, $field);
        }

        return $value;
    }

    public static function add(int $a, int $b): int
    {
        if (($b > 0 && $a > PHP_INT_MAX - $b) || ($b < 0 && $a < PHP_INT_MIN - $b)) {
            BillingArithmeticException::raise(BillingArithmeticException::INTEGER_OVERFLOW, 'add');
        }

        return self::assertInt($a + $b, 'add');
    }

    public static function subtract(int $a, int $b): int
    {
        if (($b > 0 && $a < PHP_INT_MIN + $b) || ($b < 0 && $a > PHP_INT_MAX + $b)) {
            BillingArithmeticException::raise(BillingArithmeticException::INTEGER_OVERFLOW, 'subtract');
        }

        return self::assertInt($a - $b, 'subtract');
    }

    public static function negate(int $value): int
    {
        if ($value === PHP_INT_MIN) {
            BillingArithmeticException::raise(BillingArithmeticException::INTEGER_OVERFLOW, 'negate');
        }

        return self::assertInt(-$value, 'negate');
    }

    public static function multiply(int $a, int $b, int $max = PHP_INT_MAX, string $code = BillingArithmeticException::INTEGER_OVERFLOW): int
    {
        if ($max < 1 || ! in_array($code, self::OVERFLOW_CODES, true)) {
            BillingArithmeticException::raise(BillingArithmeticException::OUT_OF_RANGE, 'multiply');
        }
        if ($a === 0 || $b === 0) {
            return 0;
        }
        if ($a === PHP_INT_MIN || $b === PHP_INT_MIN) {
            BillingArithmeticException::raise(BillingArithmeticException::INTEGER_OVERFLOW, 'multiply');
        }
        $magnitudeA = $a < 0 ? -$a : $a;
        $magnitudeB = $b < 0 ? -$b : $b;
        if ($magnitudeB > intdiv($max, $magnitudeA)) {
            BillingArithmeticException::raise($code, 'multiply', ['max' => $max]);
        }

        return self::assertInt($a * $b, 'multiply');
    }

    private static function magnitude(string $unsigned, int $scale, int $maxIntDigits, string $field): int
    {
        [$integer, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
        $integer = ltrim($integer, '0');
        $fraction = rtrim($fraction, '0');
        if (strlen($integer) > $maxIntDigits) {
            BillingArithmeticException::raise(BillingArithmeticException::OUT_OF_RANGE, $field, ['maxIntDigits' => $maxIntDigits]);
        }
        if (strlen($fraction) > $scale) {
            BillingArithmeticException::raise(BillingArithmeticException::PRECISION_EXCEEDED, $field, ['scale' => $scale]);
        }
        $digits = ltrim($integer.str_pad($fraction, $scale, '0'), '0');
        if (strlen($digits) > self::MAX_DIGITS) {
            BillingArithmeticException::raise(BillingArithmeticException::OUT_OF_RANGE, $field);
        }

        return $digits === '' ? 0 : (int) $digits;
    }
}
