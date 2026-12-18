<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class TaxAmount
{
    public function __construct(
        public readonly TaxConcept $concept,
        public readonly int $baseCents,
        public readonly int $amountCents,
    ) {}

    public function negate(): self
    {
        return new self($this->concept, FixedPoint::negate($this->baseCents), FixedPoint::negate($this->amountCents));
    }
}
