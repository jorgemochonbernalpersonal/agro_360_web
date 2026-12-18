<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\DocumentTotals;
use App\Services\Billing\Economics\EconomicEngine;
use App\Services\Billing\Economics\LineResult;
use App\Services\Billing\Economics\TaxAmount;
use App\Services\Billing\Economics\TaxConcept;
use App\Services\Billing\Economics\TaxEffect;
use App\Services\Billing\Economics\TaxKind;
use PHPUnit\Framework\TestCase;

final class DocumentTotalsTest extends TestCase
{
    use BillingAssertions;

    public function test_m18_header_is_the_sum_of_rounded_lines(): void
    {
        $line = $this->line('0.333', '1.0000', '0', [$this->vat('21')]);

        $totals = $this->totals([$line, $line, $line]);

        $this->assertSame([99, 0, 99, 21, 0, 120], $this->amounts($totals));
        $this->assertSame(3, $totals->lineCount);
    }

    public function test_m21_breakdown_has_one_row_per_type_code_rate_and_effect(): void
    {
        $totals = $this->totals([
            $this->line('1.000', '100.0000', '0', [$this->vat('10')]),
            $this->line('1.000', '200.0000', '0', [$this->vat('21')]),
            $this->line('1.000', '50.0000', '0', [$this->vat('0.00', 'E1')]),
            $this->line('1.000', '100.0000', '0', [$this->vat('21')]),
        ]);

        $rows = array_map(fn (TaxAmount $r) => [$r->concept->kind->value, $r->concept->code, $r->concept->rate, $r->concept->effect->value, $r->baseCents, $r->amountCents], $totals->breakdown);

        $this->assertSame([
            ['vat', null, 1000, 'add', 10000, 1000],
            ['vat', null, 2100, 'add', 30000, 6300],
            ['vat', 'E1', 0, 'add', 5000, 0],
        ], $rows);
        $this->assertSame([45000, 0, 45000, 7300, 0, 52300], $this->amounts($totals));
        $this->assertSame($totals->added, array_sum(array_map(fn (TaxAmount $r) => $r->amountCents, $totals->breakdown)));
    }

    public function test_breakdown_is_ordered_independently_of_the_order_of_the_lines(): void
    {
        $lines = [
            $this->line('1.000', '10.0000', '0', [$this->withholding('15')]),
            $this->line('1.000', '10.0000', '0', [$this->vat('21')]),
            $this->line('1.000', '10.0000', '0', [$this->vat('4')]),
            $this->line('1.000', '10.0000', '0', [$this->vat('21', 'B')]),
        ];

        $forward = $this->totals($lines);
        $reverse = $this->totals(array_reverse($lines));

        $this->assertEquals($forward, $reverse);
        $this->assertSame([400, 2100, 2100, 1500], array_map(fn (TaxAmount $r) => $r->concept->rate, $forward->breakdown));
    }

    public function test_the_same_rate_with_opposite_effects_is_not_merged(): void
    {
        $totals = $this->totals([$this->line('1.000', '100.0000', '0', [$this->vat('10'), TaxConcept::fromString(TaxKind::Vat, '10', TaxEffect::Subtract)])]);

        $this->assertCount(2, $totals->breakdown);
        $this->assertSame([10000, 0, 10000, 1000, 1000, 10000], $this->amounts($totals));
    }

    public function test_m20_invariants_hold_for_a_mixed_document(): void
    {
        $totals = $this->totals([
            $this->line('12.345', '6.7890', '3.5', [$this->vat('21'), $this->withholding('7.5')]),
            $this->line('-1.000', '5.0000', '0', [$this->vat('10')]),
            $this->line('100.000', '0.2500', '10', []),
        ]);

        $this->assertSame($totals->base + $totals->added - $totals->subtracted, $totals->total);
        $this->assertSame($totals->subtotal - $totals->discount, $totals->base);
    }

    public function test_an_empty_document_has_zero_totals(): void
    {
        $totals = $this->totals([]);

        $this->assertSame([0, 0, 0, 0, 0, 0], $this->amounts($totals));
        $this->assertSame(0, $totals->lineCount);
        $this->assertSame([], $totals->breakdown);
    }

    public function test_l12_the_document_limit_applies_to_the_sum(): void
    {
        $line = $this->line('3333333.330', '3.0000');

        $this->assertCode('DOCUMENT_LIMIT_EXCEEDED', fn () => $this->totals(array_fill(0, 11, $line)));
        $this->assertCode('DOCUMENT_LIMIT_EXCEEDED', fn () => $this->totals(array_fill(0, 11, $line->negate())));
    }

    public function test_l13_a_document_exactly_at_the_limit_is_valid_and_one_cent_over_is_not(): void
    {
        $big = $this->line('3333333.330', '3.0000');
        $nine = $this->line('0.900', '0.1000');
        $one = $this->line('0.100', '0.1000');

        $atLimit = $this->totals([...array_fill(0, 10, $big), $nine]);

        $this->assertSame(9999999999, $atLimit->total);
        $this->assertCode('DOCUMENT_LIMIT_EXCEEDED', fn () => $this->totals([...array_fill(0, 10, $big), $nine, $one]));
    }

    public function test_the_breakdown_rows_are_limited_even_when_the_header_cancels_out(): void
    {
        $positive = $this->line('3333333.330', '3.0000', '0', [TaxConcept::fromString(TaxKind::Other, '100', TaxEffect::Subtract, 'A')]);
        $negative = $this->line('-3333333.330', '3.0000', '0', [TaxConcept::fromString(TaxKind::Other, '100', TaxEffect::Subtract, 'B')]);

        $this->assertCode('DOCUMENT_LIMIT_EXCEEDED', fn () => $this->totals([...array_fill(0, 11, $positive), ...array_fill(0, 11, $negative)]));
    }

    public function test_the_breakdown_base_is_limited_too(): void
    {
        $positive = $this->line('3333333.330', '3.0000', '0', [$this->vat('0', 'A')]);
        $negative = $this->line('-3333333.330', '3.0000', '0', [$this->vat('0', 'B')]);

        $this->assertCode('DOCUMENT_LIMIT_EXCEEDED', fn () => $this->totals([...array_fill(0, 11, $positive), ...array_fill(0, 11, $negative)]));
    }

    public function test_the_header_invariants_cover_base_and_added(): void
    {
        $row = new TaxAmount($this->vat('21'), 100, 21);

        $this->assertCode('INVARIANT_VIOLATED', fn () => new DocumentTotals(100, 0, 99, 0, 0, 99, 1, []));
        $this->assertCode('INVARIANT_VIOLATED', fn () => new DocumentTotals(100, 0, 100, 20, 0, 120, 1, [$row]));
        $this->assertCode('INVARIANT_VIOLATED', fn () => new DocumentTotals(100, 0, 100, 21, 1, 120, 1, [$row]));
        $this->assertSame(121, (new DocumentTotals(100, 0, 100, 21, 0, 121, 1, [$row]))->total);
    }

    public function test_opposite_signs_cancel_before_the_document_limit_is_checked(): void
    {
        $big = $this->line('3333333.330', '3.0000');

        $totals = $this->totals([...array_fill(0, 11, $big), ...array_fill(0, 11, $big->negate())]);

        $this->assertSame(0, $totals->total);
    }

    public function test_l14_the_line_count_limit(): void
    {
        $cent = $this->line('0.100', '0.1000');

        $this->assertSame(500, $this->totals(array_fill(0, 500, $cent))->total);
        $this->assertCode('TOO_MANY_LINES', fn () => $this->totals(array_fill(0, 501, $cent)));
    }

    public function test_only_line_results_are_accepted(): void
    {
        $this->assertCode('INVALID_NUMBER', fn () => $this->totals(['x']));
    }

    public function test_m23_the_header_negation_is_exact(): void
    {
        $totals = $this->totals([
            $this->line('33.330', '1.1100', '0', [$this->vat('21', 'S')]),
            $this->line('1.000', '3.3500', '0', [$this->withholding('19')]),
        ]);
        $negated = $totals->negate();

        $this->assertSame(array_map(fn (int $v) => -$v, $this->amounts($totals)), $this->amounts($negated));
        $this->assertEquals($totals, $negated->negate());
        $this->assertSame(-777, $negated->breakdown[0]->amountCents);
        $this->assertSame($negated->breakdown[0]->concept, $totals->breakdown[0]->concept);
    }

    public function test_totals_of_negated_lines_are_the_negated_totals(): void
    {
        $lines = [$this->line('7.250', '3.3333', '12.5', [$this->vat('21')]), $this->line('1.000', '0.5000', '0', [$this->vat('1')])];

        $this->assertEquals(
            $this->totals($lines)->negate(),
            $this->totals(array_map(fn (LineResult $l) => $l->negate(), $lines)),
        );
    }

    public function test_decimal_strings_of_the_header(): void
    {
        $strings = $this->totals([$this->line('33.330', '1.1100', '0', [$this->vat('21')])])->toDecimalStrings();

        $this->assertSame(['subtotal' => '37.00', 'discount' => '0.00', 'base' => '37.00', 'added' => '7.77', 'subtracted' => '0.00', 'total' => '44.77'], $strings);
    }

    public function test_inconsistent_values_cannot_be_built(): void
    {
        $this->assertCode('INVARIANT_VIOLATED', fn () => new LineResult(100, 0, 100, 0, 0, 101));
        $this->assertCode('INVARIANT_VIOLATED', fn () => new LineResult(100, 10, 100, 0, 0, 100));
        $this->assertCode('INVARIANT_VIOLATED', fn () => new LineResult(100, 0, 100, 5, 0, 105));
        $this->assertCode('INVARIANT_VIOLATED', fn () => new DocumentTotals(100, 0, 100, 0, 0, 99, 1, []));
    }

    private function totals(array $lines): DocumentTotals
    {
        return (new EconomicEngine)->totals($lines);
    }

    private function amounts(DocumentTotals $t): array
    {
        return [$t->subtotal, $t->discount, $t->base, $t->added, $t->subtracted, $t->total];
    }
}
