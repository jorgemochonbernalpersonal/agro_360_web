<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\BillingArithmeticException;
use App\Services\Billing\Economics\EconomicEngine;
use App\Services\Billing\Economics\LineInput;
use App\Services\Billing\Economics\TaxAmount;
use App\Services\Billing\Economics\TaxConcept;
use App\Services\Billing\Economics\TaxEffect;
use App\Services\Billing\Economics\TaxKind;
use PHPUnit\Framework\TestCase;

final class OracleEquivalenceTest extends TestCase
{
    public function test_m25_lines_match_the_independent_decimal_oracle(): void
    {
        $engine = new EconomicEngine;
        $counts = ['ok' => 0, 'GROSS_OVERFLOW' => 0, 'LINE_LIMIT_EXCEEDED' => 0];
        foreach ($this->records('oracle_lines.jsonl') as $n => $record) {
            $label = "{$n}: ".json_encode($record);
            try {
                $result = $engine->calculateLine($this->input($record));
            } catch (BillingArithmeticException $e) {
                $this->assertSame($record['r'], $e->errorCode, $label);
                $counts[$e->errorCode]++;

                continue;
            }
            $expected = $record['r'];
            $this->assertIsArray($expected, $label);
            $this->assertSame(
                [$expected[0], $expected[1], $expected[2], $expected[4], $expected[5], $expected[6]],
                $this->cents($result),
                $label,
            );
            $this->assertSame($expected[3], array_map(fn (TaxAmount $t) => $t->amountCents, $result->taxes), $label);
            $counts['ok']++;
        }

        $this->assertSame(2500, array_sum($counts));
        $this->assertGreaterThan(1500, $counts['ok']);
        $this->assertGreaterThan(20, $counts['GROSS_OVERFLOW']);
        $this->assertGreaterThan(20, $counts['LINE_LIMIT_EXCEEDED']);
    }

    public function test_documents_match_the_independent_decimal_oracle(): void
    {
        $engine = new EconomicEngine;
        $valid = 0;
        $rejected = 0;
        foreach ($this->records('oracle_documents.jsonl') as $n => $record) {
            $label = "document {$n}";
            $lines = array_map(fn (array $l) => $engine->calculateLine($this->input($l)), $record['l']);
            try {
                $totals = $engine->totals($lines);
            } catch (BillingArithmeticException $e) {
                $this->assertSame($record['r'], $e->errorCode, $label);
                $rejected++;

                continue;
            }
            [$sums, $breakdown] = $record['r'];
            $this->assertSame($sums, [$totals->subtotal, $totals->discount, $totals->base, $totals->added, $totals->subtracted, $totals->total], $label);
            $this->assertSame($breakdown, array_map(
                fn (TaxAmount $r) => [$r->concept->kind->value, $r->concept->code, $r->concept->rate, $r->concept->effect->value, $r->baseCents, $r->amountCents],
                $totals->breakdown,
            ), $label);
            $valid++;
        }

        $this->assertSame(250, $valid + $rejected);
        $this->assertGreaterThan(200, $valid);
        $this->assertGreaterThan(5, $rejected);
    }

    private function records(string $file): iterable
    {
        $handle = fopen(__DIR__.'/Fixtures/'.$file, 'rb');
        $this->assertNotFalse($handle);
        while (($row = fgets($handle)) !== false) {
            yield json_decode($row, true, 512, JSON_THROW_ON_ERROR);
        }
        fclose($handle);
    }

    private function input(array $record): LineInput
    {
        $concepts = array_map(
            fn (array $c) => TaxConcept::fromString(TaxKind::from($c[0]), $c[2], TaxEffect::from($c[3]), $c[1]),
            $record['c'],
        );

        return LineInput::fromStrings($record['q'], $record['p'], $record['d'], $concepts);
    }

    private function cents($result): array
    {
        return [$result->subtotal, $result->discount, $result->base, $result->added, $result->subtracted, $result->total];
    }
}
