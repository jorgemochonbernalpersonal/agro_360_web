<?php

namespace App\Services\Billing;

use App\Models\Tax;
use App\Services\Billing\Economics\BillingArithmeticException;
use App\Services\Billing\Economics\BillingLimits;
use App\Services\Billing\Economics\DocumentTotals;
use App\Services\Billing\Economics\EconomicEngine;
use App\Services\Billing\Economics\FixedPoint;
use App\Services\Billing\Economics\JsonNumber;
use App\Services\Billing\Economics\LineInput;
use App\Services\Billing\Economics\LineResult;
use App\Services\Billing\Economics\Rounding;
use App\Services\Billing\Economics\TaxConcept;
use App\Services\Billing\Economics\TaxEffect;
use App\Services\Billing\Economics\TaxKind;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

final class InvoiceEconomicsAdapter
{
    public const NEGATIVE_NOT_ALLOWED = 'NEGATIVE_NOT_ALLOWED';

    public const TAX_REFERENCE_INVALID = 'TAX_REFERENCE_INVALID';

    public const NOT_POSITIVE = 'NOT_POSITIVE';

    public const ABOVE_MAXIMUM = 'ABOVE_MAXIMUM';

    private const VALIDATION_CODES = [
        BillingArithmeticException::INVALID_NUMBER,
        BillingArithmeticException::FLOAT_NOT_ALLOWED,
        BillingArithmeticException::PRECISION_EXCEEDED,
        BillingArithmeticException::OUT_OF_RANGE,
        BillingArithmeticException::GROSS_OVERFLOW,
        BillingArithmeticException::LINE_LIMIT_EXCEEDED,
        BillingArithmeticException::DOCUMENT_LIMIT_EXCEEDED,
        BillingArithmeticException::TOO_MANY_LINES,
        self::NEGATIVE_NOT_ALLOWED,
        self::TAX_REFERENCE_INVALID,
        self::NOT_POSITIVE,
        self::ABOVE_MAXIMUM,
    ];

    private const FIELDS = [
        'quantity' => [BillingLimits::SCALE_QUANTITY, BillingLimits::QUANTITY_INT_DIGITS],
        'unit_price' => [BillingLimits::SCALE_PRICE, BillingLimits::PRICE_INT_DIGITS],
        'discount' => [BillingLimits::SCALE_PERCENT, BillingLimits::PERCENT_INT_DIGITS],
        'tax_rate' => [BillingLimits::SCALE_PERCENT, BillingLimits::PERCENT_INT_DIGITS],
        'subtotal' => [BillingLimits::MONEY_SCALE, BillingLimits::QUANTITY_INT_DIGITS],
    ];

    private EconomicEngine $engine;

    public function __construct()
    {
        $this->engine = new EconomicEngine;
    }

    public function line(array $item, ?Tax $tax): array
    {
        return $this->guard(null, function () use ($item, $tax) {
            $input = $this->input($item, $tax);

            return $this->lineArray($input, $this->engine->calculateLine($input), $tax);
        });
    }

    public function totals(array $items, Collection $taxRatesById): array
    {
        $results = [];
        foreach (array_values($items) as $index => $item) {
            $reference = $item['tax_id'] ?? null;
            $tax = is_scalar($reference) ? $taxRatesById->get($reference) : null;
            $results[] = $this->guard($index, fn () => $this->engine->calculateLine($this->input($item, $tax)));
        }

        return $this->totalsArray($this->guard(null, fn () => $this->engine->totals($results)));
    }

    public function flat(mixed $subtotal, mixed $taxRate): array
    {
        return $this->guard(null, function () use ($subtotal, $taxRate) {
            $cents = $this->field($subtotal, 'subtotal');
            $rate = $this->field($taxRate, 'tax_rate');
            $this->assertNotNegative(['subtotal' => $cents, 'tax_rate' => $rate]);
            $concept = TaxConcept::fromString(TaxKind::Vat, FixedPoint::format($rate, BillingLimits::SCALE_PERCENT), TaxEffect::Add);
            $input = new LineInput($cents * 10, 10 ** BillingLimits::SCALE_PRICE, 0, [$concept]);

            return $this->totalsArray($this->engine->totals([$this->engine->calculateLine($input)])) + ['tax_rate' => FixedPoint::format($rate, BillingLimits::SCALE_PERCENT)];
        });
    }

    public function fieldError(mixed $value, string $field, bool $positive = false, ?int $maximum = null): ?string
    {
        try {
            $scaled = $this->field($value, $field);
            $this->assertNotNegative([$field => $scaled]);
            if ($positive && $scaled === 0) {
                throw new BillingArithmeticException(self::NOT_POSITIVE, $field);
            }
            if ($maximum !== null && $scaled > $maximum) {
                throw new BillingArithmeticException(self::ABOVE_MAXIMUM, $field);
            }

            return null;
        } catch (BillingArithmeticException $e) {
            return in_array($e->errorCode, self::VALIDATION_CODES, true) ? ucfirst(EconomicInputMessages::for($e)) : 'Valor no válido.';
        }
    }

    private function totalsArray(DocumentTotals $totals): array
    {
        return [
            'gross_subtotal' => FixedPoint::format($totals->subtotal),
            'discount_amount' => FixedPoint::format($totals->discount),
            'tax_base' => FixedPoint::format($totals->base),
            'tax_amount' => FixedPoint::format($totals->added),
            'total' => FixedPoint::format($totals->total),
            'effective_tax_rate' => $this->effectiveRate($totals),
        ];
    }

    private function input(array $item, ?Tax $tax): LineInput
    {
        $this->assertTaxReference($item['tax_id'] ?? null, $tax);
        $quantity = $this->field($item['quantity'] ?? null, 'quantity');
        $price = $this->field($item['unit_price'] ?? null, 'unit_price');
        $discount = $this->field($item['discount_percentage'] ?? null, 'discount');
        $this->assertNotNegative(['quantity' => $quantity, 'unit_price' => $price, 'discount' => $discount]);

        return new LineInput($quantity, $price, $discount, $this->concepts($tax));
    }

    private function assertTaxReference(mixed $reference, ?Tax $tax): void
    {
        if ($reference === null || $reference === '') {
            return;
        }
        if ($tax === null || ! is_scalar($reference) || (string) $tax->id !== (string) $reference) {
            throw new BillingArithmeticException(self::TAX_REFERENCE_INVALID, 'tax_id');
        }
    }

    private function assertNotNegative(array $values): void
    {
        foreach ($values as $field => $value) {
            if ($value < 0) {
                throw new BillingArithmeticException(self::NEGATIVE_NOT_ALLOWED, $field);
            }
        }
    }

    private function field(mixed $value, string $field): int
    {
        [$scale, $digits] = self::FIELDS[$field];

        return $this->scaled($value, $scale, $digits, $field);
    }

    private function concepts(?Tax $tax): array
    {
        return $tax === null ? [] : [TaxConcept::fromString(TaxKind::Vat, $tax->rate, TaxEffect::Add)];
    }

    private function scaled(mixed $value, int $scale, int $digits, string $field): int
    {
        return match (true) {
            $value === null || $value === '' => 0,
            is_float($value) => JsonNumber::fromJsonNumber($value, $scale, $digits, $field),
            is_int($value) => FixedPoint::parse((string) $value, $scale, $digits, $field),
            is_string($value) => FixedPoint::parse(trim($value), $scale, $digits, $field),
            default => throw new BillingArithmeticException(BillingArithmeticException::INVALID_NUMBER, $field),
        };
    }

    private function lineArray(LineInput $input, LineResult $result, ?Tax $tax): array
    {
        return [
            'quantity' => FixedPoint::format($input->quantity, BillingLimits::SCALE_QUANTITY),
            'unit_price' => FixedPoint::format($input->unitPrice, BillingLimits::SCALE_PRICE),
            'discount_percentage' => FixedPoint::format($input->discount, BillingLimits::SCALE_PERCENT),
            'subtotal' => FixedPoint::format($result->subtotal),
            'discount_amount' => FixedPoint::format($result->discount),
            'tax_base' => FixedPoint::format($result->base),
            'tax_rate' => FixedPoint::format($input->concepts[0]->rate ?? 0, BillingLimits::SCALE_PERCENT),
            'tax_amount' => FixedPoint::format($result->added),
            'total' => FixedPoint::format($result->total),
        ];
    }

    private function effectiveRate(DocumentTotals $totals): string
    {
        if ($totals->added <= 0 || $totals->base <= 0) {
            return FixedPoint::format(0, 4);
        }
        $scaled = FixedPoint::multiply($totals->added, 1_000_000);

        return FixedPoint::format(Rounding::divide($scaled, $totals->base), 4);
    }

    private function guard(?int $index, callable $work): mixed
    {
        try {
            return $work();
        } catch (BillingArithmeticException $e) {
            if (! in_array($e->errorCode, self::VALIDATION_CODES, true)) {
                Log::error('Fallo técnico del motor económico', ['code' => $e->errorCode, 'field' => $e->field]);
                throw $e;
            }

            throw $this->translate($e, $index);
        }
    }

    private function translate(BillingArithmeticException $e, ?int $index): EconomicInputException
    {
        $field = $index === null ? $e->field : "items.{$index}.{$e->field}";
        $prefix = $index === null ? '' : 'Línea '.($index + 1).': ';

        $message = EconomicInputMessages::for($e);

        return new EconomicInputException($e->errorCode, $field, $prefix.($prefix === '' ? ucfirst($message) : $message));
    }
}
