<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class EconomicEngine
{
    public function calculateLine(LineInput $line): LineResult
    {
        $gross = FixedPoint::multiply($line->quantity, $line->unitPrice, BillingLimits::GROSS_MAX, BillingArithmeticException::GROSS_OVERFLOW);
        $subtotal = $this->lineAmount('subtotal', Rounding::divide($gross, BillingLimits::GROSS_DIVISOR));
        $discount = $this->lineAmount('discount', $this->percentOf($subtotal, $line->discount));
        $base = $this->lineAmount('base', FixedPoint::subtract($subtotal, $discount));
        $taxes = [];
        $added = 0;
        $subtracted = 0;
        foreach ($line->concepts as $concept) {
            $amount = $this->lineAmount('tax', $this->percentOf($base, $concept->rate));
            $taxes[] = new TaxAmount($concept, $base, $amount);
            if ($concept->effect === TaxEffect::Add) {
                $added = FixedPoint::add($added, $amount);
            } else {
                $subtracted = FixedPoint::add($subtracted, $amount);
            }
        }
        $this->lineAmount('added', $added);
        $this->lineAmount('subtracted', $subtracted);
        $total = $this->lineAmount('total', FixedPoint::subtract(FixedPoint::add($base, $added), $subtracted));

        return new LineResult($subtotal, $discount, $base, $added, $subtracted, $total, $taxes);
    }

    public function totals(array $lines): DocumentTotals
    {
        if (count($lines) > BillingLimits::MAX_LINES) {
            BillingArithmeticException::raise(BillingArithmeticException::TOO_MANY_LINES, 'lines', ['max' => BillingLimits::MAX_LINES]);
        }
        $sums = array_fill(0, 6, 0);
        $rows = [];
        foreach ($lines as $line) {
            if (! $line instanceof LineResult) {
                BillingArithmeticException::raise(BillingArithmeticException::INVALID_NUMBER, 'lines');
            }
            foreach ([$line->subtotal, $line->discount, $line->base, $line->added, $line->subtracted, $line->total] as $i => $value) {
                $sums[$i] = FixedPoint::add($sums[$i], $value);
            }
            $rows = $this->addBreakdown($rows, $line);
        }
        uasort($rows, fn (TaxAmount $a, TaxAmount $b) => $a->concept->compare($b->concept));
        $this->documentAmounts($sums, $rows);

        return new DocumentTotals(...$sums, lineCount: count($lines), breakdown: array_values($rows));
    }

    private function addBreakdown(array $rows, LineResult $line): array
    {
        foreach ($line->taxes as $tax) {
            $key = $tax->concept->key();
            $current = $rows[$key] ?? new TaxAmount($tax->concept, 0, 0);
            $rows[$key] = new TaxAmount(
                $tax->concept,
                FixedPoint::add($current->baseCents, $tax->baseCents),
                FixedPoint::add($current->amountCents, $tax->amountCents),
            );
        }

        return $rows;
    }

    private function documentAmounts(array $sums, array $rows): void
    {
        $values = $sums;
        foreach ($rows as $row) {
            $values[] = $row->baseCents;
            $values[] = $row->amountCents;
        }
        $max = BillingLimits::documentMaxCents();
        foreach ($values as $value) {
            if ($value > $max || $value < -$max) {
                BillingArithmeticException::raise(BillingArithmeticException::DOCUMENT_LIMIT_EXCEEDED, 'document', ['max' => $max]);
            }
        }
    }

    private function percentOf(int $amount, int $percent): int
    {
        return Rounding::divide(FixedPoint::multiply($amount, $percent), BillingLimits::PERCENT_DIVISOR);
    }

    private function lineAmount(string $field, int $cents): int
    {
        if ($cents > BillingLimits::lineMaxCents() || $cents < -BillingLimits::lineMaxCents()) {
            BillingArithmeticException::raise(BillingArithmeticException::LINE_LIMIT_EXCEEDED, $field, ['max' => BillingLimits::lineMaxCents()]);
        }

        return $cents;
    }
}
