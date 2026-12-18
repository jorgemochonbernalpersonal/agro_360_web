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
    ];

    private const LABELS = [
        'quantity' => 'cantidad',
        'unit_price' => 'precio unitario',
        'discount' => 'descuento',
        'rate' => 'tipo impositivo',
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
            $tax = $taxRatesById->get($item['tax_id'] ?? null);
            $results[] = $this->guard($index, fn () => $this->engine->calculateLine($this->input($item, $tax)));
        }
        $totals = $this->guard(null, fn () => $this->engine->totals($results));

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
        $quantity = $this->scaled($item['quantity'] ?? null, BillingLimits::SCALE_QUANTITY, BillingLimits::QUANTITY_INT_DIGITS, 'quantity');
        $price = $this->scaled($item['unit_price'] ?? null, BillingLimits::SCALE_PRICE, BillingLimits::PRICE_INT_DIGITS, 'unit_price');
        $discount = $this->scaled($item['discount_percentage'] ?? null, BillingLimits::SCALE_PERCENT, BillingLimits::PERCENT_INT_DIGITS, 'discount');
        foreach (['quantity' => $quantity, 'unit_price' => $price, 'discount' => $discount] as $field => $value) {
            if ($value < 0) {
                throw new BillingArithmeticException(self::NEGATIVE_NOT_ALLOWED, $field);
            }
        }

        return new LineInput($quantity, $price, $discount, $this->concepts($tax));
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

        $message = $this->message($e);

        return new EconomicInputException($e->errorCode, $field, $prefix.($prefix === '' ? ucfirst($message) : $message));
    }

    private function message(BillingArithmeticException $e): string
    {
        $label = self::LABELS[$e->field] ?? 'valor';

        return match ($e->errorCode) {
            BillingArithmeticException::INVALID_NUMBER => "el campo {$label} no es un número válido.",
            BillingArithmeticException::FLOAT_NOT_ALLOWED,
            BillingArithmeticException::PRECISION_EXCEEDED => "el campo {$label} tiene más decimales de los admitidos.",
            BillingArithmeticException::OUT_OF_RANGE,
            BillingArithmeticException::GROSS_OVERFLOW => "el campo {$label} excede el máximo admitido.",
            BillingArithmeticException::LINE_LIMIT_EXCEEDED => 'el importe de la línea supera el máximo de '.$this->euros(BillingLimits::lineMaxCents()).' €.',
            BillingArithmeticException::DOCUMENT_LIMIT_EXCEEDED => 'el total del documento supera el máximo de '.$this->euros(BillingLimits::documentMaxCents()).' €.',
            BillingArithmeticException::TOO_MANY_LINES => 'el documento no puede tener más de '.BillingLimits::MAX_LINES.' líneas.',
            default => "el campo {$label} no puede ser negativo.",
        };
    }

    private function euros(int $cents): string
    {
        return number_format(intdiv($cents, 100), 0, ',', '.').','.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
