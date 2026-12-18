<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class Rounding
{
    public static function divide(int $numerator, int $divisor): int
    {
        if ($divisor <= 0) {
            BillingArithmeticException::raise(BillingArithmeticException::INVALID_NUMBER, 'divisor');
        }
        if ($numerator === PHP_INT_MIN) {
            BillingArithmeticException::raise(BillingArithmeticException::INTEGER_OVERFLOW, 'rounding');
        }
        $magnitude = $numerator < 0 ? -$numerator : $numerator;
        $half = intdiv($divisor, 2);
        if ($magnitude > PHP_INT_MAX - $half) {
            BillingArithmeticException::raise(BillingArithmeticException::INTEGER_OVERFLOW, 'rounding');
        }
        $quotient = intdiv($magnitude + $half, $divisor);

        return $numerator < 0 ? -$quotient : $quotient;
    }
}
