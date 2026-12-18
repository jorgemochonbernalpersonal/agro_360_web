<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\JsonNumber;
use PHPUnit\Framework\TestCase;

final class JsonNumberTest extends TestCase
{
    use BillingAssertions;

    public function test_e09_a_decoded_json_number_converts_exactly(): void
    {
        $this->assertSame(11100, JsonNumber::fromJsonNumber(1.11, 4, 6));
        $this->assertSame(33330, JsonNumber::fromJsonNumber(33.33, 3, 7));
        $this->assertSame(-5, JsonNumber::fromJsonNumber(-0.05, 2, 3));
        $this->assertSame(0, JsonNumber::fromJsonNumber(0.0, 2, 3));
        $this->assertSame(0, JsonNumber::fromJsonNumber(-0.0, 2, 3));
        $this->assertSame(2100, JsonNumber::fromJsonNumber(21.0, 2, 3));
    }

    public function test_json_decoding_is_the_real_source_of_the_float(): void
    {
        $decoded = json_decode('{"p":1.11,"q":33.330,"d":12.5}', true);
        $this->assertSame(11100, JsonNumber::fromJsonNumber($decoded['p'], 4, 6));
        $this->assertSame(33330, JsonNumber::fromJsonNumber($decoded['q'], 3, 7));
        $this->assertSame(1250, JsonNumber::fromJsonNumber($decoded['d'], 2, 3));
    }

    public function test_e10_a_float_that_is_not_the_decimal_it_looks_like_is_rejected(): void
    {
        $this->assertCode('PRECISION_EXCEEDED', fn () => JsonNumber::fromJsonNumber(0.1 + 0.2, 4, 6));
        $this->assertCode('PRECISION_EXCEEDED', fn () => JsonNumber::fromJsonNumber(1.00001, 4, 6));
    }

    public function test_e11_huge_values_are_out_of_range(): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => JsonNumber::fromJsonNumber(1.0E+25, 4, 6));
        $this->assertCode('OUT_OF_RANGE', fn () => JsonNumber::fromJsonNumber(-1.0E+25, 4, 6));
    }

    public function test_huge_floats_never_saturate_whatever_the_caller_asks(): void
    {
        $this->assertCode('OUT_OF_RANGE', fn () => JsonNumber::fromJsonNumber(1.0E+22, 3, 30));
        $this->assertCode('OUT_OF_RANGE', fn () => JsonNumber::fromJsonNumber(1.0E+19, 2, 30));
    }

    public function test_e12_non_finite_values_are_invalid(): void
    {
        $this->assertCode('INVALID_NUMBER', fn () => JsonNumber::fromJsonNumber(NAN, 4, 6));
        $this->assertCode('INVALID_NUMBER', fn () => JsonNumber::fromJsonNumber(INF, 4, 6));
    }

    public function test_conversion_does_not_depend_on_the_precision_ini_setting(): void
    {
        $previous = ini_set('precision', '3');
        try {
            $this->assertSame(11100, JsonNumber::fromJsonNumber(1.11, 4, 6));
            $this->assertCode('PRECISION_EXCEEDED', fn () => JsonNumber::fromJsonNumber(0.1 + 0.2, 4, 6));
        } finally {
            ini_set('precision', (string) $previous);
        }
    }
}
