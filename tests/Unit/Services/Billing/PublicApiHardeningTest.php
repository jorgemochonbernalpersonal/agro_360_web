<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\DocumentTotals;
use App\Services\Billing\Economics\FixedPoint;
use App\Services\Billing\Economics\LineResult;
use App\Services\Billing\Economics\TaxAmount;
use App\Services\Billing\Economics\TaxConcept;
use App\Services\Billing\Economics\TaxEffect;
use App\Services\Billing\Economics\TaxKind;
use PHPUnit\Framework\TestCase;

final class PublicApiHardeningTest extends TestCase
{
    use BillingAssertions;

    public function test_document_totals_enforce_document_limits(): void
    {
        $max = 9_999_999_999;
        $this->assertCode('DOCUMENT_LIMIT_EXCEEDED', fn () => new DocumentTotals($max + 1, 0, $max + 1, 0, 0, $max + 1, 1));
        $this->assertCode('DOCUMENT_LIMIT_EXCEEDED', fn () => new DocumentTotals(PHP_INT_MAX - 1, 0, PHP_INT_MAX - 1, 0, 0, PHP_INT_MAX - 1, 1));
        $this->assertSame($max, (new DocumentTotals($max, 0, $max, 0, 0, $max, 1))->total);
    }

    public function test_document_totals_validate_line_count(): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => new DocumentTotals(0, 0, 0, 0, 0, 0, -5));
        $this->assertCode('OUT_OF_RANGE', fn () => new DocumentTotals(0, 0, 0, 0, 0, 0, 501));
        $this->assertSame(500, (new DocumentTotals(0, 0, 0, 0, 0, 0, 500))->lineCount);
    }

    public function test_document_totals_validate_breakdown_shape(): void
    {
        $this->assertCode('INVALID_NUMBER', fn () => new DocumentTotals(0, 0, 0, 0, 0, 0, 0, [1]));
        $row = new TaxAmount($this->vat21(), 100, 21);
        $this->assertCode('INVALID_NUMBER', fn () => new DocumentTotals(100, 0, 100, 21, 0, 121, 1, ['k' => $row]));
    }

    public function test_document_totals_with_empty_breakdown_cannot_declare_taxes(): void
    {
        $this->assertCode('INVARIANT_VIOLATED', fn () => new DocumentTotals(100, 0, 100, 50, 0, 150, 1, []));
        $this->assertCode('INVARIANT_VIOLATED', fn () => new DocumentTotals(100, 0, 100, 0, 50, 50, 1, []));
    }

    public function test_line_result_rejects_tax_rows_inconsistent_with_the_base(): void
    {
        $wrongAmount = new TaxAmount($this->vat21(), 100, 999);
        $this->assertCode('INVARIANT_VIOLATED', fn () => new LineResult(100, 0, 100, 999, 0, 1099, [$wrongAmount]));
        $wrongBase = new TaxAmount($this->vat21(), 90, 19);
        $this->assertCode('INVARIANT_VIOLATED', fn () => new LineResult(100, 0, 100, 19, 0, 119, [$wrongBase]));
    }

    public function test_line_result_rejects_cancelling_tax_rows(): void
    {
        $rows = [new TaxAmount($this->vat21(), 100, 5), new TaxAmount($this->vat21(), 100, -5)];
        $this->assertCode('INVARIANT_VIOLATED', fn () => new LineResult(100, 0, 100, 0, 0, 100, $rows));
    }

    public function test_line_result_accepts_a_consistent_tax_row(): void
    {
        $row = new TaxAmount($this->vat21(), 100, 21);
        $this->assertSame(121, (new LineResult(100, 0, 100, 21, 0, 121, [$row]))->total);
    }

    public function test_format_rejects_scales_outside_the_supported_range(): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::format(12345, -1));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::format(12345, 19));
        $this->assertSame('123.45', FixedPoint::format(12345, 2));
        $this->assertSame('12345', FixedPoint::format(12345, 0));
    }

    public function test_multiply_only_accepts_known_error_codes_and_positive_maximums(): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::multiply(PHP_INT_MAX, 2, PHP_INT_MAX, 'FOO'));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::multiply(2, 2, 0));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::multiply(2, 2, -5));
        $this->assertCode('GROSS_OVERFLOW', fn () => FixedPoint::multiply(10, 10, 50, 'GROSS_OVERFLOW'));
        $this->assertSame(0, FixedPoint::multiply(0, 5, 1));
    }

    public function test_negate_decimal_string_applies_the_length_limit(): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::negateDecimalString(str_repeat('9', 5000)));
        $this->assertSame('-12.5', FixedPoint::negateDecimalString('12.5'));
    }

    private function vat21(): TaxConcept
    {
        return new TaxConcept(TaxKind::Vat, 2100, TaxEffect::Add);
    }
}
