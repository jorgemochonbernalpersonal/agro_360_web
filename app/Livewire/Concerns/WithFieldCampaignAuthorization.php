<?php

namespace App\Livewire\Concerns;

use App\Models\Campaign;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Autorización de escritura de las campañas de campo (Viticulturist\Campaign\*), aplicada en la propia acción.
 *
 * Ni el middleware de rol de la ruta ni mount() se vuelven a ejecutar en /livewire/update, y un snapshot de Livewire
 * está firmado pero no ligado a un usuario: quien lo reutiliza llega directamente a activate(), toggleActive() o save().
 * Equivale a WithHarvestCampaignAuthorization (campañas de vendimia), que exige el rol de bodega en lugar del de campo.
 */
trait WithFieldCampaignAuthorization
{
    /**
     * Mismo criterio que role:viticulturist,producer de las rutas y que CampaignPolicy::viewAny.
     */
    protected function authorizeFieldCampaignRole(): void
    {
        abort_unless(Auth::user()?->hasViticulturistAccess(), 403);
    }

    /**
     * Relee la campaña del usuario bajo bloqueo de fila y ejecuta la operación solo si la Policy la permite sobre su
     * estado persistido actual (propietario y no bloqueada). El bloqueo serializa la escritura con quien cierra la
     * campaña (firma de cierre, API), que actualiza esa misma fila sin transacción propia. Una campaña ajena no se
     * encuentra (404) y una denegada no escribe nada, tampoco en las demás campañas del usuario.
     *
     * @param callable(Campaign): mixed $operation
     */
    protected function withLockedCampaign(string $ability, int $campaignId, callable $operation): mixed
    {
        $this->authorizeFieldCampaignRole();

        return DB::transaction(function () use ($ability, $campaignId, $operation) {
            $campaign = Campaign::forViticulturist((int) Auth::id())->lockForUpdate()->findOrFail($campaignId);
            Gate::authorize($ability, $campaign);

            return $operation($campaign);
        });
    }
}
