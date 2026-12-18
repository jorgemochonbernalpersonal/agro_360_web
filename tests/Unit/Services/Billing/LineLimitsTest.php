<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\BillingArithmeticException;
use App\Services\Billing\Economics\BillingLimits;
use App\Services\Billing\Economics\EconomicEngine;
use App\Services\Billing\Economics\LineInput;
use App\Services\Billing\Economics\LineResult;
use App\Services\Billing\Economics\TaxAmount;
use App\Services\Billing\Economics\TaxConcept;
use App\Services\Billing\Economics\TaxEffect;
use App\Services\Billing\Economics\TaxKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LineLimitsTest extends TestCase
{
    use BillingAssertions;

    public function test_l01_subtotal_exactly_at_the_limit_is_valid(): void
    {
        $this->assertSame([999999999, 0, 999999999, 0, 0, 999999999], $this->cents($this->line('3333333.330', '3.0000')));
    }

    public function test_l02_subtotal_one_cent_over_the_limit_is_rejected(): void
    {
        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => $this->line('3333333.333', '3.0000'));
    }

    public function test_l03_total_exactly_at_the_limit_is_valid(): void
    {
        $result = $this->line('826446.280', '10.0000', '0', [$this->vat('21')]);

        $this->assertSame([826446280, 0, 826446280, 173553719, 0, 999999999], $this->cents($result));
    }

    public function test_l04_the_total_is_limited_even_when_the_subtotal_fits(): void
    {
        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => $this->line('826446.281', '10.0000', '0', [$this->vat('21')]));
    }

    public function test_l05_gross_overflow_is_detected_before_multiplying(): void
    {
        $this->assertCode('GROSS_OVERFLOW', fn () => $this->line('9999999.999', '999999.9999'));
        $this->assertCode('GROSS_OVERFLOW', fn () => $this->line('-9999999.999', '999999.9999'));
        $this->assertCode('GROSS_OVERFLOW', fn () => $this->line('-9999999.999', '-999999.9999'));
    }

    public function test_l06_a_large_quantity_with_a_tiny_price_is_not_a_false_rejection(): void
    {
        $this->assertSame([100000, 0, 100000, 0, 0, 100000], $this->cents($this->line('9999999.999', '0.0001')));
    }

    public function test_l07_l08_the_gross_boundary_is_exact(): void
    {
        $quantity = 9999999999;
        $lastPrice = intdiv(BillingLimits::GROSS_MAX, $quantity);
        $this->assertSame(10000, $lastPrice);
        $this->assertLessThanOrEqual(BillingLimits::GROSS_MAX, $quantity * $lastPrice);
        $this->assertGreaterThan(BillingLimits::GROSS_MAX, $quantity * ($lastPrice + 1));

        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => $this->line('9999999.999', '1.0000'));
        $this->assertCode('GROSS_OVERFLOW', fn () => $this->line('9999999.999', '1.0001'));
    }

    public function test_the_gross_boundary_is_exact_for_other_quantities(): void
    {
        $engine = new EconomicEngine;
        foreach ([1, 7, 999, 123456, 3333333333, 9999999999] as $quantity) {
            $lastPrice = min(BillingLimits::OPERAND_MAX, intdiv(BillingLimits::GROSS_MAX, $quantity));
            try {
                $engine->calculateLine(new LineInput($quantity, $lastPrice, 0, []));
            } catch (BillingArithmeticException $e) {
                $this->assertSame('LINE_LIMIT_EXCEEDED', $e->errorCode, "q={$quantity}");
            }
            if ($lastPrice < BillingLimits::OPERAND_MAX) {
                $this->assertCode('GROSS_OVERFLOW', fn () => $engine->calculateLine(new LineInput($quantity, $lastPrice + 1, 0, [])));
            }
        }
    }

    public function test_the_gross_limit_is_pinned_at_exactly_ten_to_the_fourteenth_minus_one(): void
    {
        $this->assertSame(99999999999999, BillingLimits::GROSS_MAX);
        $this->assertSame(BillingLimits::GROSS_MAX, 10000001 * 9999999);
        $engine = new EconomicEngine;

        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => $engine->calculateLine(new LineInput(10000001, 9999999, 0, [])));
        $this->assertCode('GROSS_OVERFLOW', fn () => $engine->calculateLine(new LineInput(10000000, 10000000, 0, [])));
        $this->assertCode('GROSS_OVERFLOW', fn () => $engine->calculateLine(new LineInput(-10000000, 10000000, 0, [])));
    }

    public function test_each_amount_is_limited_on_its_own_with_the_field_reported(): void
    {
        $field = function (callable $call): string {
            try {
                $call();
            } catch (BillingArithmeticException $e) {
                return $e->field;
            }

            return 'none';
        };

        $this->assertSame('subtotal', $field(fn () => $this->line('9999999.999', '1.0000', '100')));
        $this->assertSame('subtotal', $field(fn () => $this->line('3333333.333', '3.0000', '100')));
        $this->assertSame('added', $field(fn () => $this->line('3333333.330', '3.0000', '0', [$this->vat('100'), $this->vat('100'), $this->withholding('100'), $this->withholding('100')])));
        $this->assertSame('total', $field(fn () => $this->line('826446.281', '10.0000', '0', [$this->vat('21')])));
    }

    public function test_operand_boundaries_are_exact(): void
    {
        $this->assertSame(0, (new LineInput(BillingLimits::OPERAND_MAX, 0, 0))->discount);
        $this->assertSame(0, (new LineInput(0, -BillingLimits::OPERAND_MAX, 0))->discount);
        $this->assertCode('OUT_OF_RANGE', fn () => new LineInput(10000000000, 0, 0));
        $this->assertCode('OUT_OF_RANGE', fn () => new LineInput(0, 10000000000, 0));
        $this->assertCode('OUT_OF_RANGE', fn () => new LineInput(-10000000000, 0, 0));
    }

    public function test_line_input_rejects_foreign_concepts_and_non_lists(): void
    {
        $this->assertCode('INVALID_NUMBER', fn () => new LineInput(1, 1, 0, ['x']));
        $this->assertCode('INVALID_NUMBER', fn () => new LineInput(1, 1, 0, ['a' => $this->vat('1')]));
    }

    public function test_concept_codes_are_validated_at_construction(): void
    {
        $this->assertSame('E1', $this->vat('21', 'E1')->code);
        $this->assertCode('INVALID_NUMBER', fn () => $this->vat('21', ''));
        $this->assertCode('INVALID_NUMBER', fn () => $this->vat('21', "\xff"));
        $this->assertCode('INVALID_NUMBER', fn () => $this->vat('21', 'a b'));
        $this->assertCode('INVALID_NUMBER', fn () => $this->vat('21', str_repeat('A', 33)));
        $this->assertSame(32, strlen((string) $this->vat('21', str_repeat('A', 32))->code));
    }

    public function test_a_line_result_cannot_be_built_outside_the_limits_or_with_foreign_taxes(): void
    {
        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => new LineResult(2000000000, 0, 2000000000, 0, 0, 2000000000));
        $this->assertCode('INVALID_NUMBER', fn () => new LineResult(0, 0, 0, 0, 0, 0, [1]));
        $this->assertCode('INVALID_NUMBER', fn () => new LineResult(0, 0, 0, 0, 0, 0, ['a' => 1]));
    }

    public static function outOfRangePercentages(): array
    {
        return [['100.01'], ['-0.01'], ['1000'], ['-5'], ['999.99']];
    }

    #[DataProvider('outOfRangePercentages')]
    public function test_l09_l10_l11_percentages_outside_zero_to_one_hundred_are_rejected(string $value): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => $this->line('1.000', '1.0000', $value));
        $this->assertCode('OUT_OF_RANGE', fn () => $this->line('1.000', '1.0000', '0', [$this->vat($value)]));
    }

    public function test_percentage_boundaries_are_accepted(): void
    {
        $this->assertSame(0, $this->line('1.000', '1.0000', '100.00')->base);
        $this->assertSame(100, $this->line('1.000', '1.0000', '0', [$this->vat('100.00')])->added);
        $this->assertSame(0, $this->line('1.000', '1.0000', '-0')->discount);
    }

    public function test_l15_operands_with_too_many_digits_are_out_of_range(): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => $this->line('10000000.000', '1.0000'));
        $this->assertCode('OUT_OF_RANGE', fn () => $this->line('1.000', '1000000.0000'));
        $this->assertCode('OUT_OF_RANGE', fn () => new LineInput(BillingLimits::OPERAND_MAX + 1, 1, 0, []));
        $this->assertCode('OUT_OF_RANGE', fn () => new LineInput(1, -BillingLimits::OPERAND_MAX - 1, 0, []));
        $this->assertCode('OUT_OF_RANGE', fn () => new LineInput(PHP_INT_MAX, PHP_INT_MAX, 0, []));
        $this->assertCode('OUT_OF_RANGE', fn () => new LineInput(PHP_INT_MIN, 1, 0, []));
        $this->assertCode('OUT_OF_RANGE', fn () => new LineInput(1, 1, BillingLimits::PERCENT_MAX + 1, []));
        $this->assertCode('OUT_OF_RANGE', fn () => new TaxConcept(TaxKind::Vat, -1, TaxEffect::Add));
    }

    public function test_every_persisted_amount_of_the_line_is_limited_in_both_signs(): void
    {
        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => $this->line('-3333333.333', '3.0000'));
        $this->assertSame(-999999999, $this->line('-3333333.330', '3.0000')->total);
        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => $this->line('-826446.281', '10.0000', '0', [$this->vat('21')]));
    }

    public function test_the_aggregate_of_concepts_is_limited_even_when_the_total_fits(): void
    {
        $concepts = [$this->vat('100'), $this->vat('100'), $this->withholding('100'), $this->withholding('100')];

        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => $this->line('3333333.330', '3.0000', '0', $concepts));
        $this->assertSame(
            [10, 0, 10, 20, 20, 10],
            $this->cents($this->line('0.100', '1.0000', '0', $concepts)),
        );
    }

    public function test_a_single_concept_over_the_limit_is_rejected_with_a_discount(): void
    {
        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => $this->line('3333333.330', '3.0000', '0', [$this->vat('100')]));
        $this->assertSame(
            [999999999, 0, 999999999, 0, 999999999, 0],
            $this->cents($this->line('3333333.330', '3.0000', '0', [$this->withholding('100')])),
        );
    }

    public function test_l16_a_failure_returns_nothing_and_leaves_the_engine_usable(): void
    {
        $input = LineInput::fromStrings('3333333.333', '3.0000', '0', [$this->vat('21')]);
        $snapshot = clone $input;
        $engine = new EconomicEngine;

        $this->assertCode('LINE_LIMIT_EXCEEDED', fn () => $engine->calculateLine($input));
        $this->assertEquals($snapshot, $input);
        $this->assertSame(4477, $engine->calculateLine(LineInput::fromStrings('33.330', '1.1100', '0', [$this->vat('21')]))->total);
    }

    public function test_the_limits_are_centralised_and_the_stricter_one_prevails(): void
    {
        $this->assertSame(999999999, BillingLimits::lineMaxCents());
        $this->assertSame(9999999999, BillingLimits::documentMaxCents());
        $this->assertSame(500, BillingLimits::MAX_LINES);
        $this->assertLessThanOrEqual(BillingLimits::LINE_COLUMN_MAX_CENTS, BillingLimits::lineMaxCents());
        $this->assertLessThanOrEqual(BillingLimits::DOCUMENT_COLUMN_MAX_CENTS, BillingLimits::documentMaxCents());
        $this->assertLessThan(PHP_INT_MAX, BillingLimits::GROSS_MAX * 90000);
        $this->assertSame(8, PHP_INT_SIZE);
    }

    public function test_tax_amount_negation_is_exact(): void
    {
        $amount = new TaxAmount($this->vat('21', 'X'), 100, 21);

        $negated = $amount->negate();

        $this->assertSame([-100, -21], [$negated->baseCents, $negated->amountCents]);
        $this->assertEquals($amount, $negated->negate());
    }
}
