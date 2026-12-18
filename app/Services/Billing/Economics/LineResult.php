<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class LineResult
{
    public function __construct(
        public readonly int $subtotal,
        public readonly int $discount,
        public readonly int $base,
        public readonly int $added,
        public readonly int $subtracted,
        public readonly int $total,
        public readonly array $taxes = [],
    ) {
        $this->assertShape();
        $expectedBase = FixedPoint::subtract($subtotal, $discount);
        $expectedTotal = FixedPoint::subtract(FixedPoint::add($base, $added), $subtracted);
        if ($base !== $expectedBase || $total !== $expectedTotal || $added !== $this->sumTaxes(TaxEffect::Add) || $subtracted !== $this->sumTaxes(TaxEffect::Subtract)) {
            BillingArithmeticException::raise(BillingArithmeticException::INVARIANT_VIOLATED, 'line');
        }
    }

    public function negate(): self
    {
        return new self(
            FixedPoint::negate($this->subtotal),
            FixedPoint::negate($this->discount),
            FixedPoint::negate($this->base),
            FixedPoint::negate($this->added),
            FixedPoint::negate($this->subtracted),
            FixedPoint::negate($this->total),
            array_map(fn (TaxAmount $tax) => $tax->negate(), $this->taxes),
        );
    }

    public function toDecimalStrings(): array
    {
        return [
            'subtotal' => FixedPoint::format($this->subtotal),
            'discount' => FixedPoint::format($this->discount),
            'base' => FixedPoint::format($this->base),
            'added' => FixedPoint::format($this->added),
            'subtracted' => FixedPoint::format($this->subtracted),
            'total' => FixedPoint::format($this->total),
        ];
    }

    private function assertShape(): void
    {
        $max = BillingLimits::lineMaxCents();
        foreach ([$this->subtotal, $this->discount, $this->base, $this->added, $this->subtracted, $this->total] as $value) {
            if ($value > $max || $value < -$max) {
                BillingArithmeticException::raise(BillingArithmeticException::LINE_LIMIT_EXCEEDED, 'line', ['max' => $max]);
            }
        }
        if (! array_is_list($this->taxes) || array_filter($this->taxes, fn ($t) => ! $t instanceof TaxAmount) !== []) {
            BillingArithmeticException::raise(BillingArithmeticException::INVALID_NUMBER, 'taxes');
        }
        foreach ($this->taxes as $tax) {
            $this->assertTax($tax, $max);
        }
    }

    private function assertTax(TaxAmount $tax, int $max): void
    {
        if ($tax->amountCents > $max || $tax->amountCents < -$max) {
            BillingArithmeticException::raise(BillingArithmeticException::LINE_LIMIT_EXCEEDED, 'tax', ['max' => $max]);
        }
        $expected = Rounding::divide(FixedPoint::multiply($tax->baseCents, $tax->concept->rate), BillingLimits::PERCENT_DIVISOR);
        if ($tax->baseCents !== $this->base || $tax->amountCents !== $expected) {
            BillingArithmeticException::raise(BillingArithmeticException::INVARIANT_VIOLATED, 'tax');
        }
    }

    private function sumTaxes(TaxEffect $effect): int
    {
        $sum = 0;
        foreach ($this->taxes as $tax) {
            if ($tax->concept->effect === $effect) {
                $sum = FixedPoint::add($sum, $tax->amountCents);
            }
        }

        return $sum;
    }
}
