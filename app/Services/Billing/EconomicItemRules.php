<?php

namespace App\Services\Billing;

use App\Rules\Billing\EconomicDecimal;

final class EconomicItemRules
{
    public static function lineRules(?string $flow): array
    {
        if (! app(BillingEngineSelector::class)->enabledFor($flow)) {
            return [
                'items.*.quantity' => 'required|numeric|min:0.001',
                'items.*.unit_price' => 'required|numeric|min:0',
                'items.*.discount_percentage' => 'nullable|numeric|min:0|max:100',
            ];
        }

        return [
            'items.*.quantity' => ['required', new EconomicDecimal('quantity', positive: true)],
            'items.*.unit_price' => ['required', new EconomicDecimal('unit_price')],
            'items.*.discount_percentage' => ['nullable', new EconomicDecimal('discount', maximum: 10000)],
        ];
    }
}
