<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\Tax;
use App\Services\Billing\Economics\BillingArithmeticException;
use App\Services\Billing\Economics\FixedPoint;
use Illuminate\Validation\ValidationException;

final class WineSaleApiTotals
{
    public function __construct(
        private readonly BillingEngineSelector $selector,
        private readonly InvoiceEconomicsAdapter $adapter,
    ) {}

    public function enabled(): bool
    {
        return $this->selector->enabledFor(BillingEngineSelector::PRODUCT_SALE);
    }

    public function forNew(array $validated): array
    {
        return $this->asValidation(function () use ($validated) {
            $subtotal = $validated['subtotal'] ?? null;
            if ($subtotal === null) {
                $this->assertNoTotalWithoutSubtotal($validated);

                return [];
            }
            if (($validated['tax_rate'] ?? null) === null) {
                throw new EconomicInputException('TAX_RATE_REQUIRED', 'tax_rate', 'Indica el tipo impositivo (0 si la operación no lleva impuesto).');
            }
            $flat = $this->adapter->flat($subtotal, $validated['tax_rate']);

            return $this->header($flat) + ['tax_rate' => $flat['tax_rate']];
        });
    }

    public function assertRate(array $validated): void
    {
        if (($validated['tax_rate'] ?? null) === null) {
            return;
        }
        $message = $this->adapter->fieldError($validated['tax_rate'], 'tax_rate');
        if ($message !== null) {
            throw ValidationException::withMessages(['tax_rate' => [$message]]);
        }
    }

    public function forInvoice(Invoice $invoice): array
    {
        return $this->asValidation(function () use ($invoice) {
            $items = $invoice->items()->get();
            if ($items->isEmpty()) {
                return $this->header($this->adapter->flat($invoice->subtotal, $invoice->tax_rate));
            }
            $taxes = Tax::whereIn('id', $items->pluck('tax_id')->filter())->get()->keyBy('id');
            $totals = $this->adapter->totals(
                $items->map(fn ($item) => $item->only(['quantity', 'unit_price', 'discount_percentage', 'tax_id']))->all(),
                $taxes,
            );
            $this->assertMatchesStoredLines($items, $totals['total']);

            return $this->header($totals);
        });
    }

    private function header(array $totals): array
    {
        return [
            'subtotal' => $totals['gross_subtotal'],
            'discount_amount' => $totals['discount_amount'],
            'tax_base' => $totals['tax_base'],
            'tax_amount' => $totals['tax_amount'],
            'total_amount' => $totals['total'],
        ];
    }

    private function assertNoTotalWithoutSubtotal(array $validated): void
    {
        if (($validated['total_amount'] ?? null) !== null) {
            throw new EconomicInputException('SUBTOTAL_REQUIRED', 'subtotal', 'Indica el subtotal para que el servidor calcule el total.');
        }
    }

    private function assertMatchesStoredLines(iterable $items, string $engineTotal): void
    {
        $stored = 0;
        foreach ($items as $item) {
            $stored += FixedPoint::parse((string) $item->total, 3, 10, 'total');
        }
        if ($stored !== FixedPoint::parse($engineTotal, 2, 10, 'total') * 10) {
            throw new EconomicInputException('LINES_INCONSISTENT', 'items', 'Los importes guardados de las líneas no coinciden con el cálculo del motor económico; revisa la factura antes de recalcular.');
        }
    }

    private function asValidation(callable $work): array
    {
        try {
            return $work();
        } catch (EconomicInputException $e) {
            throw ValidationException::withMessages([$e->field => [$e->getMessage()]]);
        } catch (BillingArithmeticException $e) {
            throw ValidationException::withMessages(['items' => ['No se pudo calcular el documento con el motor económico.']]);
        }
    }
}
