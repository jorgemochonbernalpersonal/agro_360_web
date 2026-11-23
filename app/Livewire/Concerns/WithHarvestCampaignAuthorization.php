<?php

namespace App\Livewire\Concerns;

use App\Models\Campaign;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Autorización de escritura de las campañas de vendimia (Winery\Harvest\Campaigns\*), aplicada en la propia acción.
 *
 * Ni el middleware de rol de la ruta ni mount() se vuelven a ejecutar en /livewire/update, y un snapshot de Livewire
 * está firmado pero no ligado a un usuario: quien lo reutiliza llega directamente a save(), delete() o toggleActive().
 */
trait WithHarvestCampaignAuthorization
{
    /**
     * Mismo criterio que role:winery,producer de las rutas. No depende del plan (decisión A, SEG-CAMPAÑAS).
     */
    protected function authorizeHarvestCampaignRole(): void
    {
        abort_unless(Auth::user()?->hasWineryAccess(), 403);
    }

    /**
     * Relee la campaña del usuario bajo bloqueo de fila y ejecuta la operación solo si la Policy la permite sobre su
     * estado persistido actual (propietario y no bloqueada). El bloqueo serializa la escritura con quien cierra la
     * campaña (firma de cierre, API), que actualiza esa misma fila sin transacción propia.
     *
     * @param callable(Campaign): mixed $operation
     */
    protected function withLockedCampaign(string $ability, int $campaignId, callable $operation): mixed
    {
        $this->authorizeHarvestCampaignRole();

        return DB::transaction(function () use ($ability, $campaignId, $operation) {
            $campaign = Campaign::forViticulturist((int) Auth::id())->lockForUpdate()->findOrFail($campaignId);
            Gate::authorize($ability, $campaign);

            return $operation($campaign);
        });
    }
}
