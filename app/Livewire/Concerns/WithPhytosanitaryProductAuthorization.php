<?php

namespace App\Livewire\Concerns;

use App\Models\PhytosanitaryProduct;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Exists;

/**
 * Authorization for the notebook forms that reference a phytosanitary product (own or global catalogue only).
 */
trait WithPhytosanitaryProductAuthorization
{
    /**
     * Runs on every request: the route role middleware is not applied again on /livewire/update.
     */
    public function bootWithPhytosanitaryProductAuthorization(): void
    {
        abort_unless((bool) Auth::user()?->hasViticulturistAccess(), 403);
    }

    protected function availableProductRule(): Exists
    {
        return PhytosanitaryProduct::availableExistsRule((int) Auth::id());
    }

    protected function findAvailableProduct(mixed $productId): ?PhytosanitaryProduct
    {
        if (! is_numeric($productId)) {
            return null;
        }

        return PhytosanitaryProduct::availableTo((int) Auth::id())->whereKey($productId)->first();
    }
}
