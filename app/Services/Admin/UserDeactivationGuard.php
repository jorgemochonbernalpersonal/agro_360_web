<?php

namespace App\Services\Admin;

use App\Models\User;

class UserDeactivationGuard
{
    public function blockReason(User $actor, User $target): ?string
    {
        if ($target->id === $actor->id) {
            return __('No puedes desactivarte a ti mismo.');
        }

        if ($target->isAdmin()) {
            return __('No puedes desactivar a otro administrador.');
        }

        return null;
    }

    public function deleteBlockReason(User $actor, User $target): ?string
    {
        if ($target->isAdmin()) {
            return __('No puedes eliminar a un administrador.');
        }

        if ($target->id === $actor->id) {
            return __('No puedes eliminarte a ti mismo.');
        }

        return null;
    }

    public function roleChangeBlockReason(User $target, string $newRole): ?string
    {
        if ($target->isAdmin() && $newRole !== User::ROLE_ADMIN) {
            return __('No puedes quitar el rol de administrador.');
        }

        return null;
    }
}
