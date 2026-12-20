<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\SupervisorWinery;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Support\Facades\DB;

class UserRegistrationService
{
    public function isPublicRegistrationOpen(): bool
    {
        return AppSetting::getBool('registration_open', true);
    }

    /**
     * Crea un usuario nuevo y sus relaciones organizativas en una transacción.
     * $userData debe incluir: name, email, password (hashed), role, dni, can_login,
     * password_must_reset, is_founder.
     */
    public function createUserWithRelationships(array $userData, ?User $creator): User
    {
        return DB::transaction(function () use ($userData, $creator) {
            $user = User::create($userData);

            if (! $creator) {
                return $user;
            }

            if ($creator->isSupervisor() && $userData['role'] === 'winery') {
                SupervisorWinery::create([
                    'supervisor_id' => $creator->id,
                    'winery_id' => $user->id,
                    'assigned_by' => $creator->id,
                ]);
            }

            if ($creator->hasWineryAccess() && $userData['role'] === 'viticulturist') {
                WineryViticulturist::create([
                    'winery_id' => $creator->id,
                    'viticulturist_id' => $user->id,
                    'source' => 'own',
                    'assigned_by' => $creator->id,
                ]);
            }

            if ($creator->hasViticulturistAccess() && $userData['role'] === 'viticulturist') {
                $creatorWinery = $creator->wineries->first();

                if ($creatorWinery) {
                    WineryViticulturist::create([
                        'winery_id' => $creatorWinery->id,
                        'viticulturist_id' => $user->id,
                        'source' => WineryViticulturist::SOURCE_VITICULTURIST,
                        'parent_viticulturist_id' => $creator->id,
                        'assigned_by' => $creator->id,
                    ]);
                }
            }

            return $user;
        });
    }

    /**
     * Devuelve true si el código es válido y quedan plazas de fundador.
     */
    public function isFounder(string $founderCode): bool
    {
        if ($founderCode === '') {
            return false;
        }

        $configCode = config('app.founder_code', '');

        return $configCode !== ''
            && hash_equals($configCode, $founderCode)
            && User::where('is_founder', true)->count() < config('app.founder_max_slots', 25);
    }
}
