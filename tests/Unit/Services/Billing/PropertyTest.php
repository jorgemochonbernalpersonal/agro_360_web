<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\EconomicEngine;
use App\Services\Billing\Economics\LineInput;
use App\Services\Billing\Economics\LineResult;
use App\Services\Billing\Economics\TaxConcept;
use App\Services\Billing\Economics\TaxEffect;
use App\Services\Billing\Economics\TaxKind;
use PHPUnit\Framework\TestCase;

final class PropertyTest extends TestCase
{
    use BillingAssertions;

    public function test_m19_the_header_is_the_exact_sum_of_the_lines(): void
    {
        mt_srand(20261218);
        $engine = new EconomicEngine;
        for ($document = 0; $document < 2; $document++) {
            $lines = [];
            for ($i = 0; $i < 500; $i++) {
                $lines[] = $engine->calculateLine($this->randomInput(mt_rand(0, 3) === 0 ? -1 : 1));
            }

            $totals = $engine->totals($lines);

            $this->assertSame(array_sum(array_map(fn (LineResult $l) => $l->subtotal, $lines)), $totals->subtotal);
            $this->assertSame(array_sum(array_map(fn (LineResult $l) => $l->discount, $lines)), $totals->discount);
            $this->assertSame(array_sum(array_map(fn (LineResult $l) => $l->base, $lines)), $totals->base);
            $this->assertSame(array_sum(array_map(fn (LineResult $l) => $l->added, $lines)), $totals->added);
            $this->assertSame(array_sum(array_map(fn (LineResult $l) => $l->subtracted, $lines)), $totals->subtracted);
            $this->assertSame(array_sum(array_map(fn (LineResult $l) => $l->total, $lines)), $totals->total);
            $this->assertSame($totals->base + $totals->added - $totals->subtracted, $totals->total);
        }
    }

    public function test_m22_sign_symmetry_for_five_thousand_cases(): void
    {
        mt_srand(20261218);
        $engine = new EconomicEngine;
        for ($i = 0; $i < 5000; $i++) {
            $positive = $this->randomInput();
            $flipQuantity = new LineInput(-$positive->quantity, $positive->unitPrice, $positive->discount, $positive->concepts);
            $flipPrice = new LineInput($positive->quantity, -$positive->unitPrice, $positive->discount, $positive->concepts);
            $bothFlipped = new LineInput(-$positive->quantity, -$positive->unitPrice, $positive->discount, $positive->concepts);

            $reference = $engine->calculateLine($positive);

            $this->assertEquals($reference->negate(), $engine->calculateLine($flipQuantity), "case {$i} quantity");
            $this->assertEquals($reference->negate(), $engine->calculateLine($flipPrice), "case {$i} price");
            $this->assertEquals($reference, $engine->calculateLine($bothFlipped), "case {$i} both");
        }
    }

    public function test_the_total_invariant_and_determinism_hold_for_random_lines(): void
    {
        mt_srand(77);
        $engine = new EconomicEngine;
        for ($i = 0; $i < 2000; $i++) {
            $input = $this->randomInput(mt_rand(0, 1) === 1 ? 1 : -1, mt_rand(0, 1) === 1 ? 1 : -1);
            $first = $engine->calculateLine($input);

            $this->assertSame($first->base + $first->added - $first->subtracted, $first->total);
            $this->assertSame($first->subtotal - $first->discount, $first->base);
            $this->assertEquals($first, $engine->calculateLine($input));
            $this->assertSame($first->added, array_sum(array_map(
                fn ($t) => $t->concept->effect === TaxEffect::Add ? $t->amountCents : 0,
                $first->taxes,
            )));
        }
    }

    public function test_the_order_of_the_lines_does_not_change_the_header(): void
    {
        mt_srand(5);
        $engine = new EconomicEngine;
        $lines = [];
        for ($i = 0; $i < 60; $i++) {
            $lines[] = $engine->calculateLine($this->randomInput(mt_rand(0, 1) === 1 ? 1 : -1));
        }
        $reference = $engine->totals($lines);

        for ($round = 0; $round < 5; $round++) {
            shuffle($lines);
            $this->assertEquals($reference, $engine->totals($lines));
        }
    }

    public function test_every_amount_has_exactly_two_decimals_when_formatted(): void
    {
        mt_srand(11);
        $engine = new EconomicEngine;
        for ($i = 0; $i < 300; $i++) {
            foreach ($engine->calculateLine($this->randomInput())->toDecimalStrings() as $text) {
                $this->assertMatchesRegularExpression('/\A-?\d+\.\d{2}\z/', $text);
            }
        }
    }

    private function randomInput(int $quantitySign = 1, int $priceSign = 1): LineInput
    {
        $concepts = [];
        for ($i = 0, $n = mt_rand(0, 3); $i < $n; $i++) {
            $concepts[] = new TaxConcept(
                [TaxKind::Vat, TaxKind::Withholding, TaxKind::AgriculturalCompensation, TaxKind::Other][mt_rand(0, 3)],
                mt_rand(0, 10000),
                mt_rand(0, 1) === 1 ? TaxEffect::Add : TaxEffect::Subtract,
                [null, 'A', 'B'][mt_rand(0, 2)],
            );
        }

        return new LineInput($quantitySign * mt_rand(0, 100000), $priceSign * mt_rand(0, 1000000), mt_rand(0, 10000), $concepts);
    }
}
