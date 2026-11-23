<?php

namespace App\Policies;

use App\Models\Campaign;
use App\Models\User;

class CampaignPolicy
{
    /**
     * Determinar si el usuario puede ver cualquier campaña.
     */
    public function viewAny(User $user): bool
    {
        // Solo viticultores pueden ver campañas
        return $user->hasViticulturistAccess();
    }

    /**
     * Determinar si el usuario puede ver la campaña.
     */
    public function view(User $user, Campaign $campaign): bool
    {
        // Solo el viticultor dueño puede ver su campaña
        return $campaign->viticulturist_id === $user->id;
    }

    /**
     * Determinar si el usuario puede crear campañas.
     */
    public function create(User $user): bool
    {
        // Solo viticultores pueden crear campañas
        return $user->hasViticulturistAccess();
    }

    /**
     * Determinar si el usuario puede actualizar la campaña.
     * Las campañas bloqueadas (firmadas para PAC) son inmutables.
     */
    public function update(User $user, Campaign $campaign): bool
    {
        return $campaign->viticulturist_id === $user->id && ! $campaign->locked_at;
    }

    /**
     * Determinar si el usuario puede eliminar la campaña.
     * Las campañas bloqueadas no se pueden eliminar.
     */
    public function delete(User $user, Campaign $campaign): bool
    {
        return $campaign->viticulturist_id === $user->id && ! $campaign->locked_at;
    }

    /**
     * Determinar si el usuario puede activar la campaña.
     * Las campañas bloqueadas no se activan directamente.
     */
    public function activate(User $user, Campaign $campaign): bool
    {
        return $campaign->viticulturist_id === $user->id && ! $campaign->locked_at;
    }

    /**
     * Determinar si el usuario puede firmar la campaña (validación intermedia y final).
     * No exige `! locked_at`: el cierre operativo (API) y las firmas pueden ocurrir en momentos distintos, así que las
     * firmas pendientes de una campaña cerrada se completan después. La inmutabilidad de cada firma ya registrada la
     * comprueba la acción de firma sobre la fila bloqueada.
     */
    public function sign(User $user, Campaign $campaign): bool
    {
        return $campaign->viticulturist_id === $user->id;
    }
}
