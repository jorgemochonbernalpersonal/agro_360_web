<?php

namespace App\Services\Accounts;

use App\Models\Campaign;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class AccountDeletionService
{
    public const ADMIN = 'admin';

    public function __construct(private AccountRetentionPolicy $policy) {}

    public function blockCode(User $user): ?string
    {
        return $user->isAdmin() ? self::ADMIN : $this->policy->retentionCategory($user);
    }

    public function blockReason(User $user): ?string
    {
        return $this->describe($this->blockCode($user));
    }

    public function delete(User $user): ?string
    {
        try {
            return $this->describe($this->remove($user));
        } catch (QueryException $e) {
            report($e);

            return __('No se pudo eliminar el usuario: tiene datos asociados que lo impiden. Considera desactivarlo en su lugar.');
        }
    }

    public function remove(User $user): ?string
    {
        return DB::transaction(function () use ($user) {
            $current = User::whereKey($user->id)->lockForUpdate()->first();

            if ($current === null) {
                return null;
            }

            $code = $this->blockCode($current);

            if ($code === null) {
                Campaign::where('viticulturist_id', $current->id)->delete();
                $current->tokens()->delete();
                $current->delete();
            }

            return $code;
        });
    }

    private function describe(?string $code): ?string
    {
        return match ($code) {
            self::ADMIN => __('No puedes eliminar a un administrador.'),
            AccountRetentionPolicy::ECONOMIC => __('Esta cuenta conserva documentación económica. No se puede eliminar; desactívala en su lugar.'),
            AccountRetentionPolicy::ACTIVITY => __('Esta cuenta tiene actividad o datos de negocio que deben conservarse. No se puede eliminar; desactívala en su lugar.'),
            AccountRetentionPolicy::RELATIONS => __('Esta cuenta mantiene vinculaciones con otras cuentas. Finaliza las vinculaciones antes de eliminarla.'),
            default => null,
        };
    }
}
