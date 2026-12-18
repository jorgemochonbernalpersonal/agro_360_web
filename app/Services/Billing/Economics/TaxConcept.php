<?php

declare(strict_types=1);

namespace App\Services\Billing\Economics;

final class TaxConcept
{
    public function __construct(
        public readonly TaxKind $kind,
        public readonly int $rate,
        public readonly TaxEffect $effect,
        public readonly ?string $code = null,
    ) {
        if ($code !== null && preg_match('/\A[\x21-\x7E]{1,32}\z/', $code) !== 1) {
            BillingArithmeticException::raise(BillingArithmeticException::INVALID_NUMBER, 'code');
        }
        if ($rate < 0 || $rate > BillingLimits::PERCENT_MAX) {
            BillingArithmeticException::raise(BillingArithmeticException::OUT_OF_RANGE, 'rate');
        }
    }

    public static function fromString(TaxKind $kind, mixed $rate, TaxEffect $effect, ?string $code = null): self
    {
        $hundredths = FixedPoint::parse($rate, BillingLimits::SCALE_PERCENT, BillingLimits::PERCENT_INT_DIGITS, 'rate');

        return new self($kind, $hundredths, $effect, $code);
    }

    public function compare(self $other): int
    {
        return $this->kind->order() <=> $other->kind->order()
            ?: ($this->code !== null) <=> ($other->code !== null)
            ?: strcmp($this->code ?? '', $other->code ?? '')
            ?: $this->rate <=> $other->rate
            ?: $this->effect->order() <=> $other->effect->order();
    }

    public function key(): string
    {
        return json_encode([$this->kind->value, $this->code, $this->rate, $this->effect->value], JSON_THROW_ON_ERROR);
    }
}
