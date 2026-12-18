<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class BillingLimits
{
    public const SCALE_QUANTITY = 3;

    public const SCALE_PRICE = 4;

    public const SCALE_PERCENT = 2;

    public const QUANTITY_INT_DIGITS = 7;

    public const PRICE_INT_DIGITS = 6;

    public const PERCENT_INT_DIGITS = 3;

    public const MAX_STRING_LENGTH = 64;

    public const OPERAND_MAX = 9_999_999_999;

    public const PERCENT_MAX = 10_000;

    public const GROSS_MAX = 99_999_999_999_999;

    public const LINE_BUSINESS_MAX_CENTS = 999_999_999;

    public const LINE_COLUMN_MAX_CENTS = 999_999_999;

    public const DOCUMENT_BUSINESS_MAX_CENTS = 9_999_999_999;

    public const DOCUMENT_COLUMN_MAX_CENTS = 99_999_999_999;

    public const MAX_LINES = 500;

    public const MONEY_SCALE = 2;

    public const GROSS_DIVISOR = 100_000;

    public const PERCENT_DIVISOR = 10_000;

    public static function lineMaxCents(): int
    {
        return min(self::LINE_BUSINESS_MAX_CENTS, self::LINE_COLUMN_MAX_CENTS);
    }

    public static function documentMaxCents(): int
    {
        return min(self::DOCUMENT_BUSINESS_MAX_CENTS, self::DOCUMENT_COLUMN_MAX_CENTS);
    }
}
