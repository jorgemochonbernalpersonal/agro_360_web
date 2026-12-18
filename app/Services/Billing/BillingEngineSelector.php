<?php

namespace App\Services\Billing;

final class BillingEngineSelector
{
    public const STANDARD_INVOICE = 'standard_invoice';

    public const PRODUCT_SALE = 'product_sale';

    public const PRODUCER_SALE = 'producer_sale';

    private const AUTHORIZED = [self::STANDARD_INVOICE, self::PRODUCT_SALE, self::PRODUCER_SALE];

    public function enabledFor(?string $flow): bool
    {
        if ($flow === null || ! in_array($flow, self::AUTHORIZED, true)) {
            return false;
        }
        $enabled = config('billing.engine_flows', []);

        return is_array($enabled) && in_array($flow, $enabled, true);
    }
}
