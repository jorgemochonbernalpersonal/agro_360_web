<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class LineInput
{
    public function __construct(
        public readonly int $quantity,
        public readonly int $unitPrice,
        public readonly int $discount,
        public readonly array $concepts = [],
    ) {
        self::assertWithin($quantity, -BillingLimits::OPERAND_MAX, BillingLimits::OPERAND_MAX, 'quantity');
        self::assertWithin($unitPrice, -BillingLimits::OPERAND_MAX, BillingLimits::OPERAND_MAX, 'unit_price');
        self::assertWithin($discount, 0, BillingLimits::PERCENT_MAX, 'discount');
        if (! array_is_list($concepts) || array_filter($concepts, fn ($c) => ! $c instanceof TaxConcept) !== []) {
            BillingArithmeticException::raise(BillingArithmeticException::INVALID_NUMBER, 'concepts');
        }
    }

    public static function fromStrings(mixed $quantity, mixed $unitPrice, mixed $discount, array $concepts = []): self
    {
        return new self(
            FixedPoint::parse($quantity, BillingLimits::SCALE_QUANTITY, BillingLimits::QUANTITY_INT_DIGITS, 'quantity'),
            FixedPoint::parse($unitPrice, BillingLimits::SCALE_PRICE, BillingLimits::PRICE_INT_DIGITS, 'unit_price'),
            FixedPoint::parse($discount, BillingLimits::SCALE_PERCENT, BillingLimits::PERCENT_INT_DIGITS, 'discount'),
            $concepts,
        );
    }

    private static function assertWithin(int $value, int $min, int $max, string $field): void
    {
        if ($value < $min || $value > $max) {
            BillingArithmeticException::raise(BillingArithmeticException::OUT_OF_RANGE, $field);
        }
    }
}
