<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class JsonNumber
{
    public static function fromJsonNumber(float $value, int $scale, int $maxIntDigits, string $field = 'value'): int
    {
        if (is_nan($value) || is_infinite($value)) {
            BillingArithmeticException::raise(BillingArithmeticException::INVALID_NUMBER, $field);
        }
        $text = sprintf('%.'.$scale.'F', $value);
        if ((float) $text !== $value) {
            BillingArithmeticException::raise(BillingArithmeticException::PRECISION_EXCEEDED, $field, ['scale' => $scale]);
        }

        return FixedPoint::parse($text, $scale, $maxIntDigits, $field);
    }
}
