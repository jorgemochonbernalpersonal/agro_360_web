<?php

namespace Tests\Unit\Services;

use App\Models\Tax;
use App\Services\InvoiceService;
use Illuminate\Support\Collection;
use Tests\TestCase;

class InvoiceEconomicContractTest extends TestCase
{
    private InvoiceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new InvoiceService;
    }

    public function test_agricultural_precision_quantity_in_thousandths_and_price_in_ten_thousandths(): void
    {
        $line = $this->service->calculateVatLine(
            ['quantity' => '33.330', 'unit_price' => '1.1100', 'discount_percentage' => 0],
            $this->tax(21),
        );

        $this->assertEqualsWithDelta(37.00, $line['subtotal'], 0.0000001);
        $this->assertEqualsWithDelta(7.77, $line['tax_amount'], 0.0000001);
        $this->assertEqualsWithDelta(44.77, $line['total'], 0.0000001);
    }

    public function test_discount_then_tax_with_sub_cent_intermediates(): void
    {
        $line = $this->service->calculateVatLine(
            ['quantity' => '1250.500', 'unit_price' => '0.4325', 'discount_percentage' => 5],
            $this->tax(10),
        );

        $this->assertEqualsWithDelta(540.84, $line['subtotal'], 0.0000001);
        $this->assertEqualsWithDelta(27.04, $line['discount_amount'], 0.0000001);
        $this->assertEqualsWithDelta(513.80, $line['tax_base'], 0.0000001);
        $this->assertEqualsWithDelta(51.38, $line['tax_amount'], 0.0000001);
        $this->assertEqualsWithDelta(565.18, $line['total'], 0.0000001);
    }

    public function test_half_cent_rounds_away_from_zero_in_both_signs(): void
    {
        $positive = $this->service->calculateVatLine(['quantity' => 1, 'unit_price' => '0.005'], $this->tax(0));
        $negative = $this->service->calculateVatLine(['quantity' => -1, 'unit_price' => '0.005'], $this->tax(0));

        $this->assertEqualsWithDelta(0.01, $positive['total'], 0.0000001);
        $this->assertEqualsWithDelta(-0.01, $negative['total'], 0.0000001);
    }

    public function test_large_harvest_quantity_keeps_cent_exactness(): void
    {
        $line = $this->service->calculateVatLine(
            ['quantity' => '18500.000', 'unit_price' => '0.3850'],
            $this->tax(10),
        );

        $this->assertEqualsWithDelta(7122.50, $line['subtotal'], 0.0000001);
        $this->assertEqualsWithDelta(712.25, $line['tax_amount'], 0.0000001);
        $this->assertEqualsWithDelta(7834.75, $line['total'], 0.0000001);
    }

    public function test_irpf_line_with_agricultural_precision_deducts_withholding(): void
    {
        $line = $this->service->calculateIrpfLine(['quantity' => '12400.500', 'unit_price' => '0.2750', 'tax_rate' => 2]);

        $this->assertEqualsWithDelta(3410.14, $line['subtotal'], 0.0000001);
        $this->assertEqualsWithDelta(68.20, $line['tax_amount'], 0.0000001);
        $this->assertEqualsWithDelta(3341.94, $line['total'], 0.0000001);
    }

    public function test_irpf_line_half_cent_edge(): void
    {
        $line = $this->service->calculateIrpfLine(['quantity' => '3.333', 'unit_price' => '1.0050', 'tax_rate' => 19]);

        $this->assertEqualsWithDelta(3.35, $line['subtotal'], 0.0000001);
        $this->assertEqualsWithDelta(0.64, $line['tax_amount'], 0.0000001);
        $this->assertEqualsWithDelta(2.71, $line['total'], 0.0000001);
    }

    public function test_vat_header_is_the_sum_of_rounded_lines_not_the_rounded_sum_of_raw_values(): void
    {
        $items = array_fill(0, 3, ['quantity' => '0.333', 'unit_price' => '1.0000', 'tax_id' => 1]);

        $totals = $this->service->calculateVatTotals($items, new Collection([1 => $this->tax(21)]));

        $this->assertEqualsWithDelta(0.99, $totals['gross_subtotal'], 0.0000001);
        $this->assertEqualsWithDelta(0.21, $totals['tax_amount'], 0.0000001);
        $this->assertEqualsWithDelta(1.20, $totals['total'], 0.0000001);
    }

    public function test_vat_totals_with_mixed_rates_match_the_sum_of_line_totals(): void
    {
        $taxes = new Collection([1 => $this->tax(21), 2 => $this->tax(10), 3 => $this->tax(0)]);
        $items = [
            ['quantity' => '33.330', 'unit_price' => '1.1100', 'tax_id' => 1],
            ['quantity' => '1250.500', 'unit_price' => '0.4325', 'discount_percentage' => 5, 'tax_id' => 2],
            ['quantity' => '7.250', 'unit_price' => '3.3333', 'discount_percentage' => 12.5, 'tax_id' => 3],
        ];

        $totals = $this->service->calculateVatTotals($items, $taxes);
        $lineTotals = array_map(fn (array $i) => $this->service->calculateVatLine($i, $taxes->get($i['tax_id']))['total'], $items);

        $this->assertEqualsWithDelta(round(array_sum($lineTotals), 2), $totals['total'], 0.0000001);
        $this->assertEqualsWithDelta($totals['tax_base'] + $totals['tax_amount'], $totals['total'], 0.0000001);
    }

    public function test_irpf_header_is_subtotal_minus_withholding_of_rounded_lines(): void
    {
        $lines = [
            ['quantity' => '12400.500', 'unit_price' => '0.2750', 'tax_rate' => 2],
            ['quantity' => '3.333', 'unit_price' => '1.0050', 'tax_rate' => 19],
        ];

        $totals = $this->service->calculateIrpfTotals($lines);

        $this->assertEqualsWithDelta(3413.49, $totals['subtotal'], 0.0000001);
        $this->assertEqualsWithDelta(68.84, $totals['tax_amount'], 0.0000001);
        $this->assertEqualsWithDelta(3344.65, $totals['total'], 0.0000001);
    }

    public function test_header_equals_sum_of_lines_for_a_deterministic_pseudo_random_set(): void
    {
        mt_srand(20261218);
        $taxes = new Collection([1 => $this->tax(21), 2 => $this->tax(10), 3 => $this->tax(4)]);

        for ($run = 0; $run < 50; $run++) {
            $items = [];
            for ($i = 0, $n = mt_rand(1, 12); $i < $n; $i++) {
                $items[] = [
                    'quantity' => number_format(mt_rand(1, 2_000_000) / 1000, 3, '.', ''),
                    'unit_price' => number_format(mt_rand(1, 50_000) / 10000, 4, '.', ''),
                    'discount_percentage' => mt_rand(0, 30),
                    'tax_id' => mt_rand(1, 3),
                ];
            }

            $totals = $this->service->calculateVatTotals($items, $taxes);
            $lines = array_map(fn (array $item) => $this->service->calculateVatLine($item, $taxes->get($item['tax_id'])), $items);

            $this->assertEqualsWithDelta(round(array_sum(array_column($lines, 'tax_base')), 2), $totals['tax_base'], 0.0000001);
            $this->assertEqualsWithDelta(round(array_sum(array_column($lines, 'tax_amount')), 2), $totals['tax_amount'], 0.0000001);
            $this->assertEqualsWithDelta(round(array_sum(array_column($lines, 'total')), 2), $totals['total'], 0.0000001);
        }
    }

    public function test_line_is_internally_consistent_for_every_discount_step(): void
    {
        foreach ([0, 5, 12.5, 33.33, 100] as $discount) {
            $line = $this->service->calculateVatLine(
                ['quantity' => '7.250', 'unit_price' => '3.3333', 'discount_percentage' => $discount],
                $this->tax(21),
            );

            $this->assertEqualsWithDelta($line['subtotal'] - $line['discount_amount'], $line['tax_base'], 0.0000001);
            $this->assertEqualsWithDelta($line['tax_base'] + $line['tax_amount'], $line['total'], 0.0000001);
        }
    }

    public function test_negated_line_mirrors_the_positive_one_amount_for_amount(): void
    {
        $positive = $this->service->calculateVatLine(['quantity' => '3', 'unit_price' => '4.2', 'discount_percentage' => 10], $this->tax(21));
        $negative = $this->service->calculateVatLine(['quantity' => '-3', 'unit_price' => '4.2', 'discount_percentage' => 10], $this->tax(21));

        foreach (['subtotal', 'discount_amount', 'tax_base', 'tax_amount', 'total'] as $key) {
            $this->assertEqualsWithDelta(-$positive[$key], $negative[$key], 0.0000001, $key);
        }
        $this->assertEqualsWithDelta(-13.72, $negative['total'], 0.0000001);
    }

    public function test_every_amount_is_expressed_in_whole_cents(): void
    {
        $line = $this->service->calculateVatLine(
            ['quantity' => '1250.500', 'unit_price' => '0.4325', 'discount_percentage' => 5],
            $this->tax(10),
        );

        foreach (['subtotal', 'discount_amount', 'tax_base', 'tax_amount', 'total'] as $key) {
            $this->assertEqualsWithDelta(round($line[$key] * 100), $line[$key] * 100, 0.0001, $key);
        }
    }

    public function test_zero_quantity_or_zero_price_yield_zero_amounts(): void
    {
        foreach ([['quantity' => 0, 'unit_price' => '9.9999'], ['quantity' => '100.000', 'unit_price' => 0]] as $item) {
            $line = $this->service->calculateVatLine($item, $this->tax(21));

            $this->assertSame(0.0, $line['total']);
            $this->assertSame(0.0, $line['tax_amount']);
        }
    }

    private function tax(float $rate): Tax
    {
        $tax = new Tax;
        $tax->rate = $rate;

        return $tax;
    }
}
