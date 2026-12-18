<?php

namespace App\Rules\Billing;

use App\Services\Billing\InvoiceEconomicsAdapter;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class EconomicDecimal implements ValidationRule
{
    public function __construct(
        private readonly string $field,
        private readonly bool $positive = false,
        private readonly ?int $maximum = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $error = (new InvoiceEconomicsAdapter)->fieldError($value, $this->field, $this->positive, $this->maximum);

        if ($error !== null) {
            $fail($error);
        }
    }
}
