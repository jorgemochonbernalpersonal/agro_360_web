<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Billing;

use App\Services\Billing\Economics\BillingArithmeticException;
use App\Services\Billing\Economics\EconomicEngine;
use App\Services\Billing\Economics\LineInput;
use App\Services\Billing\Economics\LineResult;
use App\Services\Billing\Economics\TaxConcept;
use App\Services\Billing\Economics\TaxEffect;
use App\Services\Billing\Economics\TaxKind;

trait BillingAssertions
{
    private function assertCode(string $code, callable $call): void
    {
        try {
            $call();
        } catch (BillingArithmeticException $e) {
            $this->assertSame($code, $e->errorCode);

            return;
        }
        $this->fail("Expected {$code}");
    }

    private function vat(string $rate, ?string $code = null): TaxConcept
    {
        return TaxConcept::fromString(TaxKind::Vat, $rate, TaxEffect::Add, $code);
    }

    private function withholding(string $rate, ?string $code = null): TaxConcept
    {
        return TaxConcept::fromString(TaxKind::Withholding, $rate, TaxEffect::Subtract, $code);
    }

    private function line(string $quantity, string $price, string $discount = '0', array $concepts = []): LineResult
    {
        return (new EconomicEngine)->calculateLine(LineInput::fromStrings($quantity, $price, $discount, $concepts));
    }

    private function cents(LineResult $result): array
    {
        return [
            $result->subtotal,
            $result->discount,
            $result->base,
            $result->added,
            $result->subtracted,
            $result->total,
        ];
    }
}
