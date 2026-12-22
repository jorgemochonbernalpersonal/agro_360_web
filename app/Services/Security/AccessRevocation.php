<?php

namespace App\Services\Security;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AccessRevocation
{
    public function revoke(User $user): void
    {
        $user->tokens()->delete();
        $this->endWebAccess($user);
    }

    public function endWebAccess(User $user): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();

        $this->endOtherSessions($user);
    }

    public function claimForEmailOwner(User $user): void
    {
        $user->forceFill([
            'password' => Hash::make(Str::random(40)),
            'password_must_reset' => false,
            'email_verified_at' => now(),
            'google_id' => null,
            'apple_id' => null,
        ]);

        $this->revoke($user);
    }

    private function endOtherSessions(User $user): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))
            ->table(config('session.table'))
            ->where('user_id', $user->getKey())
            ->where('id', '!=', session()->getId())
            ->delete();
    }
}
