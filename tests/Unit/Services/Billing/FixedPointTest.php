<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\FixedPoint;
use App\Services\Billing\Economics\Rounding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FixedPointTest extends TestCase
{
    use BillingAssertions;

    public static function invalidStrings(): array
    {
        return [
            'comma' => ['1,5'],
            'leading space' => [' 1.5'],
            'trailing space' => ['1.5 '],
            'trailing newline' => ["1.5\n"],
            'plus sign' => ['+1.5'],
            'exponent' => ['1e3'],
            'hex' => ['0x10'],
            'no integer part' => ['.5'],
            'no decimals' => ['5.'],
            'empty' => [''],
            'double sign' => ['--1'],
            'thousands' => ['1.000,5'],
            'letters' => ['abc'],
            'two dots' => ['1.2.3'],
            'unicode digit' => ["\u{0661}"],
        ];
    }

    #[DataProvider('invalidStrings')]
    public function test_e01_e03_rejects_malformed_numbers(string $input): void
    {
        $this->assertCode('INVALID_NUMBER', fn () => FixedPoint::parse($input, 3, 7));
    }

    public function test_e04_extra_non_zero_decimals_are_never_rounded(): void
    {
        $this->assertCode('PRECISION_EXCEEDED', fn () => FixedPoint::parse('1.2345', 3, 7));
        $this->assertCode('PRECISION_EXCEEDED', fn () => FixedPoint::parse('0.0001', 3, 7));
    }

    public function test_e05_e13_trailing_zeros_and_leading_zeros_are_accepted(): void
    {
        $this->assertSame(11200, FixedPoint::parse('1.12000', 4, 6));
        $this->assertSame(7500, FixedPoint::parse('007.500', 3, 7));
        $this->assertSame(0, FixedPoint::parse('0', 3, 7));
        $this->assertSame(5, FixedPoint::parse('0.005', 3, 7));
        $this->assertSame(7000, FixedPoint::parse('7', 3, 7));
        $this->assertSame(-1500, FixedPoint::parse('-1.5', 3, 7));
    }

    public function test_e06_negative_zero_is_zero(): void
    {
        $this->assertSame(0, FixedPoint::parse('-0', 3, 7));
        $this->assertSame(0, FixedPoint::parse('-0.000', 3, 7));
        $this->assertSame(0, FixedPoint::parse('-0.00', 2, 3));
    }

    public function test_e07_null_is_not_zero(): void
    {
        $this->assertCode('INVALID_NUMBER', fn () => FixedPoint::parse(null, 3, 7));
    }

    public function test_e08_float_operand_is_rejected(): void
    {
        $this->assertCode('FLOAT_NOT_ALLOWED', fn () => FixedPoint::parse(1.5, 3, 7));
        $this->assertCode('FLOAT_NOT_ALLOWED', fn () => FixedPoint::parse(0.0, 3, 7));
    }

    public function test_e12_nan_and_infinity_are_invalid_numbers(): void
    {
        $this->assertCode('INVALID_NUMBER', fn () => FixedPoint::parse(NAN, 3, 7));
        $this->assertCode('INVALID_NUMBER', fn () => FixedPoint::parse(INF, 3, 7));
        $this->assertCode('INVALID_NUMBER', fn () => FixedPoint::parse(-INF, 3, 7));
    }

    public function test_integers_and_other_types_are_not_decimal_strings(): void
    {
        $this->assertCode('INVALID_NUMBER', fn () => FixedPoint::parse(5, 3, 7));
        $this->assertCode('INVALID_NUMBER', fn () => FixedPoint::parse(true, 3, 7));
        $this->assertCode('INVALID_NUMBER', fn () => FixedPoint::parse([], 3, 7));
    }

    public function test_e14_very_long_strings_are_rejected_without_work(): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse(str_repeat('9', 1000), 3, 7));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse('1.'.str_repeat('0', 999).'1', 3, 7));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse('1.'.str_repeat('0', 1000), 3, 7));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse(str_repeat('0', 1000).'1', 3, 7));
        $this->assertSame(1000, FixedPoint::parse(str_repeat('0', 30).'1.'.str_repeat('0', 20), 3, 7));
    }

    public function test_the_string_length_boundary_is_exactly_sixty_four(): void
    {
        $this->assertSame(1000, FixedPoint::parse(str_repeat('0', 63).'1', 3, 7));
        $this->assertSame(1000, FixedPoint::parse(str_repeat('0', 60).'1.00', 3, 7));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse(str_repeat('0', 64).'1', 3, 7));
    }

    public function test_the_caller_cannot_make_parse_saturate_to_the_maximum_integer(): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse('99999999999999999999', 0, 30));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse('-9223372036854775809', 0, 30));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse('1.99999999999999999999', 20, 30));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse('9223372036854775807', 0, 30));
        $this->assertSame(999999999999999999, FixedPoint::parse('999999999999999999', 0, 30));
        $this->assertSame(-999999999999999999, FixedPoint::parse('-999999999999999999', 0, 30));
    }

    public function test_l15_integer_digit_limit(): void
    {
        $this->assertSame(9999999999, FixedPoint::parse('9999999.999', 3, 7));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse('10000000.000', 3, 7));
        $this->assertCode('OUT_OF_RANGE', fn () => FixedPoint::parse('-10000000', 3, 7));
    }

    public static function formats(): array
    {
        return [[-5, '-0.05'], [5, '0.05'], [0, '0.00'], [100, '1.00'], [123456, '1234.56'], [-123456, '-1234.56'], [99, '0.99'], [-100, '-1.00']];
    }

    #[DataProvider('formats')]
    public function test_e15_format(int $cents, string $expected): void
    {
        $this->assertSame($expected, FixedPoint::format($cents));
    }

    public function test_format_other_scales_and_extremes(): void
    {
        $this->assertSame('1.234', FixedPoint::format(1234, 3));
        $this->assertSame('-0.0007', FixedPoint::format(-7, 4));
        $this->assertSame('42', FixedPoint::format(42, 0));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::format(PHP_INT_MIN));
        $this->assertSame('92233720368547758.07', FixedPoint::format(PHP_INT_MAX));
    }

    public function test_e16_round_trip_for_ten_thousand_deterministic_integers(): void
    {
        mt_srand(20261218);
        for ($i = 0; $i < 10000; $i++) {
            $value = mt_rand(-999999999999, 999999999999) * ($i % 7 === 0 ? 1000 : 1);
            $this->assertSame($value, FixedPoint::parse(FixedPoint::format($value), 2, 17));
        }
    }

    public function test_decimal_string_negation_keeps_every_digit(): void
    {
        $this->assertSame('-37.000', FixedPoint::negateDecimalString('37.000'));
        $this->assertSame('37.125', FixedPoint::negateDecimalString('-37.125'));
        $this->assertSame('0.000', FixedPoint::negateDecimalString('0.000'));
        $this->assertSame('0.00', FixedPoint::negateDecimalString('-0.00'));
        $this->assertSame('-5', FixedPoint::negateDecimalString('5'));
        $this->assertSame('123.456', FixedPoint::negateDecimalString(FixedPoint::negateDecimalString('123.456')));
        $this->assertCode('INVALID_NUMBER', fn () => FixedPoint::negateDecimalString('1,5'));
    }

    public function test_l17_integer_guard_detects_a_float_in_an_intermediate_step(): void
    {
        $this->assertSame(5, FixedPoint::assertInt(5, 'x'));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::assertInt(1.0E19, 'x'));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::assertInt(PHP_INT_MAX + 1, 'x'));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::assertInt('5', 'x'));
    }

    public function test_addition_checks_before_overflowing(): void
    {
        $this->assertSame(PHP_INT_MAX, FixedPoint::add(PHP_INT_MAX, 0));
        $this->assertSame(-1, FixedPoint::add(PHP_INT_MAX, PHP_INT_MIN));
        $this->assertSame(PHP_INT_MIN, FixedPoint::add(PHP_INT_MIN, 0));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::add(PHP_INT_MAX, 1));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::add(1, PHP_INT_MAX));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::add(PHP_INT_MIN, -1));
    }

    public function test_subtraction_checks_before_overflowing(): void
    {
        $this->assertSame(PHP_INT_MAX, FixedPoint::subtract(-1, PHP_INT_MIN));
        $this->assertSame(0, FixedPoint::subtract(PHP_INT_MIN, PHP_INT_MIN));
        $this->assertSame(PHP_INT_MIN, FixedPoint::subtract(-1, PHP_INT_MAX));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::subtract(0, PHP_INT_MIN));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::subtract(PHP_INT_MIN, 1));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::subtract(PHP_INT_MAX, -1));
    }

    public function test_negation_of_the_minimum_integer_is_refused(): void
    {
        $this->assertSame(-PHP_INT_MAX, FixedPoint::negate(PHP_INT_MAX));
        $this->assertSame(0, FixedPoint::negate(0));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::negate(PHP_INT_MIN));
    }

    public function test_multiplication_checks_before_overflowing(): void
    {
        $this->assertSame(0, FixedPoint::multiply(0, PHP_INT_MAX));
        $this->assertSame(0, FixedPoint::multiply(PHP_INT_MIN, 0));
        $this->assertSame(PHP_INT_MAX, FixedPoint::multiply(PHP_INT_MAX, 1));
        $this->assertSame(-PHP_INT_MAX, FixedPoint::multiply(PHP_INT_MAX, -1));
        $this->assertSame(3037000499 * 3037000499, FixedPoint::multiply(3037000499, 3037000499));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::multiply(3037000500, 3037000500));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::multiply(PHP_INT_MIN, -1));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::multiply(PHP_INT_MIN, 2));
        $this->assertCode('INTEGER_OVERFLOW', fn () => FixedPoint::multiply(PHP_INT_MAX, PHP_INT_MAX));
    }

    public function test_bounded_multiplication_reports_the_requested_code(): void
    {
        $this->assertSame(100, FixedPoint::multiply(10, 10, 100, 'GROSS_OVERFLOW'));
        $this->assertCode('GROSS_OVERFLOW', fn () => FixedPoint::multiply(10, 11, 100, 'GROSS_OVERFLOW'));
        $this->assertCode('GROSS_OVERFLOW', fn () => FixedPoint::multiply(-11, 10, 100, 'GROSS_OVERFLOW'));
    }

    public function test_rounding_is_half_away_from_zero_and_symmetric(): void
    {
        $cases = [[5, 10, 1], [4, 10, 0], [15, 10, 2], [25, 10, 3], [-5, 10, -1], [-4, 10, 0], [-15, 10, -2], [0, 10, 0],
            [50000, 100000, 1], [49999, 100000, 0], [-50000, 100000, -1], [150000, 100000, 2], [5000, 10000, 1]];
        foreach ($cases as [$n, $d, $expected]) {
            $this->assertSame($expected, Rounding::divide($n, $d), "{$n}/{$d}");
            $this->assertSame(-$expected, Rounding::divide(-$n, $d), "-{$n}/{$d}");
        }
        $this->assertCode('INTEGER_OVERFLOW', fn () => Rounding::divide(PHP_INT_MIN, 10));
        $this->assertCode('INTEGER_OVERFLOW', fn () => Rounding::divide(PHP_INT_MAX, 10));
        $this->assertCode('INVALID_NUMBER', fn () => Rounding::divide(1, 0));
        $this->assertCode('INVALID_NUMBER', fn () => Rounding::divide(1, -10));
    }
}
