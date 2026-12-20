<?php

namespace App\Livewire\Auth;

use App\Models\SupervisorViticulturist;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Component;

class ClaimAccount extends Component
{
    public string $token = '';

    public string $name = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    public bool $shareCuaderno = true;

    // Estado
    public bool $tokenValid = false;

    public bool $activated = false;

    public ?User $pendingUser = null;

    public ?string $wineryName = null;  // bodega o DO que invitó

    public string $invitorType = 'winery'; // 'winery' | 'supervisor'

    public function mount(string $token): void
    {
        $this->token = $token;

        $user = User::claimableWith($token)->first();

        if (! $user) {
            $this->tokenValid = false;

            return;
        }

        $this->tokenValid = true;
        $this->pendingUser = $user;
        $this->name = $user->name;

        if ($user->email && ! str_starts_with($user->email, 'viticultores.')) {
            $this->email = $user->email;
        }

        $wineryRelation = WineryViticulturist::where('viticulturist_id', $user->id)
            ->whereNotNull('winery_id')
            ->with('winery:id,name')
            ->first();

        if ($wineryRelation) {
            $this->invitorType = 'winery';
            $this->wineryName = $wineryRelation->winery->name;

            return;
        }

        $supervisorRelation = SupervisorViticulturist::where('viticulturist_id', $user->id)
            ->with('supervisor:id,name')
            ->first();

        if ($supervisorRelation) {
            $this->invitorType = 'supervisor';
            $this->wineryName = $supervisorRelation->supervisor->name;

            return;
        }

        $this->tokenValid = false;
    }

    public function activate(): void
    {
        if (! $this->tokenValid || ! $this->pendingUser) {
            return;
        }

        $this->validate();

        $emailMatches = false;
        $this->pendingUser = DB::transaction(function () use (&$emailMatches) {
            $pending = User::claimableWith($this->token)->whereKey($this->pendingUser->id)->lockForUpdate()->first();

            if (! $pending) {
                return null;
            }

            $previousEmail = $pending->email ?? '';
            $emailMatches = ! str_starts_with($previousEmail, 'viticultores.')
                && mb_strtolower($previousEmail) === mb_strtolower($this->email);

            $pending->update([
                'name' => $this->name,
                'email' => $this->email,
                'password' => Hash::make($this->password),
                'can_login' => true,
                'email_verified_at' => $emailMatches ? ($pending->email_verified_at ?? now()) : null,
                'invitation_token' => null,
                'invitation_expires_at' => null,
                'invitation_sent_at' => null,
            ]);

            return $pending;
        });

        if (! $this->pendingUser) {
            $this->tokenValid = false;

            return;
        }

        if (! $emailMatches) {
            $this->pendingUser->fresh()->sendEmailVerificationNotification();
        }

        if ($this->shareCuaderno) {
            if ($this->invitorType === 'supervisor') {
                SupervisorViticulturist::where('viticulturist_id', $this->pendingUser->id)
                    ->update([
                        'notebook_access' => true,
                        'notebook_granted_at' => now(),
                        'notebook_revoked_at' => null,
                    ]);
            } else {
                WineryViticulturist::where('viticulturist_id', $this->pendingUser->id)
                    ->whereNotNull('winery_id')
                    ->update([
                        'notebook_access' => true,
                        'notebook_granted_at' => now(),
                        'notebook_revoked_at' => null,
                    ]);
            }
        }

        Auth::login($this->pendingUser->fresh());
        $this->pendingUser->update(['last_login_at' => now()]);

        $this->activated = true;

        $this->redirectRoute('viticulturist.dashboard', navigate: true);
    }

    public function render()
    {
        return view('livewire.auth.claim-account')
            ->layout('layouts.guest');
    }

    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'email', 'max:255',
                'unique:users,email,'.($this->pendingUser->id ?? 0),
            ],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ];
    }

    protected function messages(): array
    {
        return [
            'name.required' => __('El nombre es obligatorio.'),
            'email.required' => __('El email es obligatorio.'),
            'email.email' => __('El email no es válido.'),
            'email.unique' => __('Este email ya está registrado.'),
            'password.required' => __('La contraseña es obligatoria.'),
            'password.confirmed' => __('Las contraseñas no coinciden.'),
        ];
    }
}
