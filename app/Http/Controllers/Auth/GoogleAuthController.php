<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Security\AccessRevocation;
use App\Services\SecurityLogger;
use App\Services\UserRegistrationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    public function redirect()
    {
        return Socialite::driver('google')->redirect();
    }

    public function callback()
    {
        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (\Exception $e) {
            SecurityLogger::logSecurityEvent('google_oauth_error', [
                'error' => $e->getMessage(),
                'ip' => request()->ip(),
            ]);

            return redirect()->route('login')
                ->withErrors(['email' => __('No se pudo completar la autenticación con Google. Inténtalo de nuevo.')]);
        }

        $user = User::where('google_id', $googleUser->getId())->first();

        if (! $user) {
            $user = User::where('email', strtolower($googleUser->getEmail()))->first();

            if ($user) {
                if ($user->awaitsActivation() && filter_var($googleUser->user['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $user->update([
                        'google_id' => $googleUser->getId(),
                        'can_login' => true,
                        'email_verified_at' => $user->email_verified_at ?? now(),
                        'invitation_token' => null,
                        'invitation_expires_at' => null,
                        'invitation_sent_at' => null,
                    ]);
                } elseif ($user->can_login) {
                    if (! filter_var($googleUser->user['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                        return redirect()->route('login')
                            ->withErrors(['email' => __('No se pudo completar la autenticación con Google. Inténtalo de nuevo.')]);
                    }

                    if (! $user->hasVerifiedEmail()) {
                        app(AccessRevocation::class)->claimForEmailOwner($user);
                    }

                    $user->update(['google_id' => $googleUser->getId()]);
                }
            }
        }

        if (! $user && ! app(UserRegistrationService::class)->isPublicRegistrationOpen()) {
            return redirect()->route('login')
                ->withErrors(['email' => __('El registro de nuevas cuentas está cerrado temporalmente.')]);
        }

        if (! $user) {
            $user = User::create([
                'name' => $googleUser->getName(),
                'email' => strtolower($googleUser->getEmail()),
                'google_id' => $googleUser->getId(),
                'email_verified_at' => now(),
                'password' => Hash::make(Str::random(32)),
                'role' => 'viticulturist',
            ]);
        }

        if (! $user->can_login) {
            SecurityLogger::logSecurityEvent('google_login_blocked_can_login', [
                'user_id' => $user->id,
                'email' => $user->email,
            ]);

            return redirect()->route('login')
                ->withErrors(['email' => __('Tu cuenta no está activada. Contacta con el administrador.')]);
        }

        Auth::login($user, remember: true);
        request()->session()->regenerate();

        $user->update(['last_login_at' => now()]);

        return redirect()->intended(route($user->dashboardRouteName()));
    }
}
