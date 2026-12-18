<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\EconomicEngine;
use App\Services\Billing\Economics\LineInput;
use App\Services\Billing\Economics\TaxAmount;
use App\Services\Billing\Economics\TaxConcept;
use App\Services\Billing\Economics\TaxEffect;
use App\Services\Billing\Economics\TaxKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LineCalculationTest extends TestCase
{
    use BillingAssertions;

    public static function ordinaryCases(): array
    {
        return [
            'M01 whole quantity' => ['10.000', '2.5000', '0', [], [2500, 0, 2500, 0, 0, 2500]],
            'M02 fractional quantity with VAT' => ['33.330', '1.1100', '0', ['21'], [3700, 0, 3700, 777, 0, 4477]],
            'M03 four decimal price' => ['1000.000', '999.9999', '0', [], [99999990, 0, 99999990, 0, 0, 99999990]],
            'M04 discount and VAT' => ['1250.500', '0.4325', '5', ['10'], [54084, 2704, 51380, 5138, 0, 56518]],
            'M05 discount with decimals' => ['7.500', '0.3350', '12.5', ['21'], [251, 31, 220, 46, 0, 266]],
            'M06 discount 50 percent' => ['1.000', '0.3000', '50', [], [30, 15, 15, 0, 0, 15]],
            'M07 half cent gross' => ['0.500', '0.0100', '0', [], [1, 0, 1, 0, 0, 1]],
            'M08 half cent tax' => ['1.000', '0.5000', '0', ['1'], [50, 0, 50, 1, 0, 51]],
            'M10 negative half cent' => ['-0.500', '0.0100', '0', [], [-1, 0, -1, 0, 0, -1]],
            'M11 negative quantity' => ['-33.330', '1.1100', '0', ['21'], [-3700, 0, -3700, -777, 0, -4477]],
            'M12 zero quantity' => ['0.000', '9.9999', '10', ['21'], [0, 0, 0, 0, 0, 0]],
            'M12 zero price' => ['5.000', '0.0000', '10', ['21'], [0, 0, 0, 0, 0, 0]],
            'M13 minimum value' => ['0.001', '0.0001', '0', ['21'], [0, 0, 0, 0, 0, 0]],
            'M27 discount 100 percent' => ['1.000', '0.3000', '100', ['21'], [30, 30, 0, 0, 0, 0]],
            'both signs negative' => ['-2.000', '-1.5000', '0', ['10'], [300, 0, 300, 30, 0, 330]],
            'negative price' => ['2.000', '-1.5000', '0', ['10'], [-300, 0, -300, -30, 0, -330]],
            'M26 gross tie 1.5 rounds up' => ['1.500', '0.0100', '0', [], [2, 0, 2, 0, 0, 2]],
            'M26 gross tie 2.5 rounds up' => ['2.500', '0.0100', '0', [], [3, 0, 3, 0, 0, 3]],
            'M26 gross tie negative' => ['-2.500', '0.0100', '0', [], [-3, 0, -3, 0, 0, -3]],
            'M26 discount tie' => ['3.000', '0.0100', '50', [], [3, 2, 1, 0, 0, 1]],
            'M26 discount tie negative' => ['-3.000', '0.0100', '50', [], [-3, -2, -1, 0, 0, -1]],
            'M26 tax tie half percent' => ['1.000', '1.0000', '0', ['0.5'], [100, 0, 100, 1, 0, 101]],
            'M26 tax tie negative' => ['-1.000', '1.0000', '0', ['0.5'], [-100, 0, -100, -1, 0, -101]],
            'below the tie' => ['1.000', '0.4900', '0', ['1'], [49, 0, 49, 0, 0, 49]],
        ];
    }

    #[DataProvider('ordinaryCases')]
    public function test_ordinary_lines_match_independently_computed_amounts(string $q, string $p, string $d, array $rates, array $expected): void
    {
        $concepts = array_map(fn (string $rate) => $this->vat($rate), $rates);

        $this->assertSame($expected, $this->cents($this->line($q, $p, $d, $concepts)));
    }

    public function test_m09_withholding_tie(): void
    {
        $result = $this->line('1.000', '3.3500', '0', [$this->withholding('19')]);

        $this->assertSame([335, 0, 335, 0, 64, 271], $this->cents($result));
    }

    public function test_m14_zero_rate_keeps_the_base_in_the_breakdown(): void
    {
        $result = $this->line('2.000', '4.5000', '0', [$this->vat('0.00', 'E1')]);

        $this->assertSame([900, 0, 900, 0, 0, 900], $this->cents($result));
        $this->assertCount(1, $result->taxes);
        $this->assertSame(900, $result->taxes[0]->baseCents);
        $this->assertSame(0, $result->taxes[0]->amountCents);
        $this->assertSame('E1', $result->taxes[0]->concept->code);
    }

    public function test_m15_several_concepts_are_computed_on_the_same_base(): void
    {
        $result = $this->line('1.000', '100.0000', '0', [$this->vat('21'), $this->withholding('15')]);

        $this->assertSame([10000, 0, 10000, 2100, 1500, 10600], $this->cents($result));
        $this->assertSame([2100, 1500], array_map(fn (TaxAmount $t) => $t->amountCents, $result->taxes));
    }

    public function test_m16_several_concepts_with_ties(): void
    {
        $result = $this->line('1.000', '0.5000', '0', [$this->vat('1'), $this->withholding('1')]);

        $this->assertSame([50, 0, 50, 1, 1, 50], $this->cents($result));
    }

    public function test_m17_concept_order_does_not_change_amounts(): void
    {
        $forward = $this->line('3.333', '7.7777', '2.5', [$this->vat('21'), $this->withholding('15'), $this->vat('4', 'X')]);
        $reverse = $this->line('3.333', '7.7777', '2.5', [$this->vat('4', 'X'), $this->withholding('15'), $this->vat('21')]);

        $this->assertSame($this->cents($forward), $this->cents($reverse));
        $this->assertSame(
            collect($forward->taxes)->map(fn (TaxAmount $t) => $t->concept->rate.':'.$t->amountCents)->sort()->values()->all(),
            collect($reverse->taxes)->map(fn (TaxAmount $t) => $t->concept->rate.':'.$t->amountCents)->sort()->values()->all(),
        );
    }

    public function test_every_kind_and_effect_is_calculated_without_knowing_the_document_type(): void
    {
        $kinds = [TaxKind::Vat, TaxKind::Withholding, TaxKind::AgriculturalCompensation, TaxKind::Other];
        foreach ($kinds as $kind) {
            $added = $this->line('1.000', '100.0000', '0', [TaxConcept::fromString($kind, '10', TaxEffect::Add)]);
            $subtracted = $this->line('1.000', '100.0000', '0', [TaxConcept::fromString($kind, '10', TaxEffect::Subtract)]);
            $this->assertSame([10000, 0, 10000, 1000, 0, 11000], $this->cents($added), $kind->value);
            $this->assertSame([10000, 0, 10000, 0, 1000, 9000], $this->cents($subtracted), $kind->value);
        }
    }

    public function test_m23_m24_negation_is_exact_and_reversible(): void
    {
        $result = $this->line('33.330', '1.1100', '0', [$this->vat('21', 'S')]);
        $negated = $result->negate();

        $this->assertSame([-3700, 0, -3700, -777, 0, -4477], $this->cents($negated));
        $this->assertSame(-777, $negated->taxes[0]->amountCents);
        $this->assertSame(-3700, $negated->taxes[0]->baseCents);
        $this->assertSame('S', $negated->taxes[0]->concept->code);
        $this->assertEquals($result, $negated->negate());
        $this->assertSame($this->cents($this->line('-33.330', '1.1100', '0', [$this->vat('21')])), $this->cents($negated));
    }

    public function test_negation_keeps_the_withholding_effect(): void
    {
        $negated = $this->line('1.000', '100.0000', '0', [$this->withholding('15')])->negate();

        $this->assertSame([-10000, 0, -10000, 0, -1500, -8500], $this->cents($negated));
        $this->assertSame(TaxEffect::Subtract, $negated->taxes[0]->concept->effect);
    }

    public function test_m28_calculation_is_deterministic_and_does_not_touch_its_input(): void
    {
        $input = LineInput::fromStrings('12.345', '6.7890', '3.5', [$this->vat('21'), $this->withholding('7.5')]);
        $snapshot = clone $input;
        $engine = new EconomicEngine;

        $first = $engine->calculateLine($input);
        $second = $engine->calculateLine($input);
        $other = (new EconomicEngine)->calculateLine(LineInput::fromStrings('12.345', '6.7890', '3.5', [$this->vat('21'), $this->withholding('7.5')]));

        $this->assertEquals($first, $second);
        $this->assertEquals($first, $other);
        $this->assertEquals($snapshot, $input);
    }

    public function test_decimal_strings_are_the_persistable_representation(): void
    {
        $strings = $this->line('33.330', '1.1100', '0', [$this->vat('21')])->toDecimalStrings();

        $this->assertSame([
            'subtotal' => '37.00',
            'discount' => '0.00',
            'base' => '37.00',
            'added' => '7.77',
            'subtracted' => '0.00',
            'total' => '44.77',
        ], $strings);
    }

    public function test_tax_concept_rate_parsing(): void
    {
        $this->assertSame(2100, $this->vat('21')->rate);
        $this->assertSame(2100, $this->vat('21.00')->rate);
        $this->assertSame(1, $this->vat('0.01')->rate);
        $this->assertSame(10000, $this->vat('100')->rate);
        $this->assertSame(0, $this->vat('0')->rate);
        $this->assertSame(0, $this->vat('-0')->rate);
        $this->assertSame(TaxKind::Vat, $this->vat('21')->kind);
        $this->assertNull($this->vat('21')->code);
    }

    public function test_the_engine_has_no_dependency_on_the_document_type(): void
    {
        $constructor = (new \ReflectionClass(EconomicEngine::class))->getConstructor();

        $this->assertNull($constructor);
    }
}
