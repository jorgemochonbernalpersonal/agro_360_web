<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\EconomicEngine;
use PHPUnit\Framework\TestCase;

final class U1ContractEquivalenceTest extends TestCase
{
    use BillingAssertions;

    public function test_agricultural_precision(): void
    {
        $this->assertSame([3700, 0, 3700, 777, 0, 4477], $this->cents($this->line('33.330', '1.1100', '0', [$this->vat('21')])));
    }

    public function test_discount_then_tax_with_sub_cent_intermediates(): void
    {
        $this->assertSame([54084, 2704, 51380, 5138, 0, 56518], $this->cents($this->line('1250.500', '0.4325', '5', [$this->vat('10')])));
    }

    public function test_half_cent_rounds_away_from_zero_in_both_signs(): void
    {
        $this->assertSame(1, $this->line('1.000', '0.0050')->total);
        $this->assertSame(-1, $this->line('-1.000', '0.0050')->total);
    }

    public function test_large_harvest_quantity_keeps_cent_exactness(): void
    {
        $this->assertSame([712250, 0, 712250, 71225, 0, 783475], $this->cents($this->line('18500.000', '0.3850', '0', [$this->vat('10')])));
    }

    public function test_withholding_line_deducts(): void
    {
        $this->assertSame([341014, 0, 341014, 0, 6820, 334194], $this->cents($this->line('12400.500', '0.2750', '0', [$this->withholding('2')])));
    }

    public function test_withholding_half_cent_edge(): void
    {
        $this->assertSame([335, 0, 335, 0, 64, 271], $this->cents($this->line('3.333', '1.0050', '0', [$this->withholding('19')])));
    }

    public function test_vat_header_is_the_sum_of_rounded_lines(): void
    {
        $line = $this->line('0.333', '1.0000', '0', [$this->vat('21')]);
        $totals = (new EconomicEngine)->totals([$line, $line, $line]);

        $this->assertSame([99, 21, 120], [$totals->subtotal, $totals->added, $totals->total]);
    }

    public function test_withholding_header_is_subtotal_minus_withholding_of_rounded_lines(): void
    {
        $totals = (new EconomicEngine)->totals([
            $this->line('12400.500', '0.2750', '0', [$this->withholding('2')]),
            $this->line('3.333', '1.0050', '0', [$this->withholding('19')]),
        ]);

        $this->assertSame([341349, 6884, 334465], [$totals->subtotal, $totals->subtracted, $totals->total]);
    }

    public function test_negated_line_mirrors_the_positive_one(): void
    {
        $positive = $this->line('3.000', '4.2000', '10', [$this->vat('21')]);
        $negative = $this->line('-3.000', '4.2000', '10', [$this->vat('21')]);

        $this->assertSame($this->cents($positive->negate()), $this->cents($negative));
        $this->assertSame(-1372, $negative->total);
    }

    public function test_zero_quantity_or_price_yield_zero(): void
    {
        $this->assertSame([0, 0, 0, 0, 0, 0], $this->cents($this->line('0.000', '9.9999', '0', [$this->vat('21')])));
        $this->assertSame([0, 0, 0, 0, 0, 0], $this->cents($this->line('100.000', '0.0000', '0', [$this->vat('21')])));
    }

    public function test_every_discount_step_is_internally_consistent(): void
    {
        foreach (['0', '5', '12.5', '33.33', '100'] as $discount) {
            $line = $this->line('7.250', '3.3333', $discount, [$this->vat('21')]);

            $this->assertSame($line->subtotal - $line->discount, $line->base, $discount);
            $this->assertSame($line->base + $line->added, $line->total, $discount);
        }
    }
}
