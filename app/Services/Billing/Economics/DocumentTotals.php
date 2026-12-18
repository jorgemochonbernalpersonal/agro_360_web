<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class DocumentTotals
{
    public function __construct(
        public readonly int $subtotal,
        public readonly int $discount,
        public readonly int $base,
        public readonly int $added,
        public readonly int $subtracted,
        public readonly int $total,
        public readonly int $lineCount,
        public readonly array $breakdown = [],
    ) {
        $this->assertShape();
        $expectedTotal = FixedPoint::subtract(FixedPoint::add($base, $added), $subtracted);
        $consistent = $base === FixedPoint::subtract($subtotal, $discount)
            && $total === $expectedTotal
            && $added === $this->sumRows(TaxEffect::Add)
            && $subtracted === $this->sumRows(TaxEffect::Subtract);
        if (! $consistent) {
            BillingArithmeticException::raise(BillingArithmeticException::INVARIANT_VIOLATED, 'document');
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
            $this->lineCount,
            array_map(fn (TaxAmount $row) => $row->negate(), $this->breakdown),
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
        if ($this->lineCount < 0 || $this->lineCount > BillingLimits::MAX_LINES) {
            BillingArithmeticException::raise(BillingArithmeticException::OUT_OF_RANGE, 'lineCount');
        }
        if (! array_is_list($this->breakdown) || array_filter($this->breakdown, fn ($row) => ! $row instanceof TaxAmount) !== []) {
            BillingArithmeticException::raise(BillingArithmeticException::INVALID_NUMBER, 'breakdown');
        }
        $values = [$this->subtotal, $this->discount, $this->base, $this->added, $this->subtracted, $this->total];
        foreach ($this->breakdown as $row) {
            array_push($values, $row->baseCents, $row->amountCents);
        }
        $max = BillingLimits::documentMaxCents();
        foreach ($values as $value) {
            if ($value > $max || $value < -$max) {
                BillingArithmeticException::raise(BillingArithmeticException::DOCUMENT_LIMIT_EXCEEDED, 'document', ['max' => $max]);
            }
        }
    }

    private function sumRows(TaxEffect $effect): int
    {
        $sum = 0;
        foreach ($this->breakdown as $row) {
            if ($row->concept->effect === $effect) {
                $sum = FixedPoint::add($sum, $row->amountCents);
            }
        }

        return $sum;
    }
}
