<?php

namespace App\Services\Accounts;

use App\Models\Campaign;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class AccountDeletionService
{
    public function __construct(private AccountRetentionPolicy $policy) {}

    public function blockReason(User $user): ?string
    {
        if ($user->isAdmin()) {
            return __('No puedes eliminar a un administrador.');
        }

        return match ($this->policy->retentionCategory($user)) {
            AccountRetentionPolicy::ECONOMIC => __('Esta cuenta conserva documentación económica. No se puede eliminar; desactívala en su lugar.'),
            AccountRetentionPolicy::ACTIVITY => __('Esta cuenta tiene actividad o datos de negocio que deben conservarse. No se puede eliminar; desactívala en su lugar.'),
            default => null,
        };
    }

    public function delete(User $user): ?string
    {
        try {
            return DB::transaction(function () use ($user) {
                $current = User::whereKey($user->id)->lockForUpdate()->first();

                if ($current === null) {
                    return null;
                }

                $reason = $this->blockReason($current);

                if ($reason === null) {
                    Campaign::where('viticulturist_id', $current->id)->delete();
                    $current->delete();
                }

                return $reason;
            });
        } catch (QueryException $e) {
            report($e);

            return __('No se pudo eliminar el usuario: tiene datos asociados que lo impiden. Considera desactivarlo en su lugar.');
        }
    }
}
