<?php

namespace Tests\Unit\Services\InventoryAudit;

use App\Services\InventoryAudit\StockQuantity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StockQuantityTest extends TestCase
{
    /** @return array<string, array{string|int|float|null, int}> */
    public static function conversions(): array
    {
        return [
            'whole' => ['400.000', 400000],
            'three decimals' => ['400.375', 400375],
            'one thousandth' => ['0.001', 1],
            'two decimals' => ['12.50', 12500],
            'integer string' => ['7', 7000],
            'negative' => ['-50.000', -50000],
            'float with binary error' => [0.1 + 0.2, 300],
            'large' => ['9999999.999', 9999999999],
            'null' => [null, 0],
            'empty' => ['', 0],
        ];
    }

    #[DataProvider('conversions')]
    public function test_milli_is_exact(string|int|float|null $input, int $expected): void
    {
        $this->assertSame($expected, StockQuantity::milli($input));
    }

    public function test_kg_round_trips_without_rounding_drift(): void
    {
        foreach (['0.001', '400.375', '-0.001', '1000.000', '-50.250'] as $text) {
            $this->assertSame($text, StockQuantity::kg(StockQuantity::milli($text)));
        }
    }

    public function test_sums_never_accumulate_float_error(): void
    {
        $total = 0;
        foreach (range(1, 1000) as $ignored) {
            $total += StockQuantity::milli('0.1');
        }

        $this->assertSame('100.000', StockQuantity::kg($total));
    }
}
