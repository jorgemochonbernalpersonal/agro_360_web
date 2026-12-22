<?php

namespace App\Livewire\Auth;

use App\Livewire\Concerns\WithToastNotifications;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

class ForgotPassword extends Component
{
    use WithToastNotifications;

    public $email = '';

    protected $rules = [
        'email' => 'required|email',
    ];

    public function sendResetLink()
    {
        $key = 'forgot-password.'.request()->ip();
        $maxAttempts = app()->environment('production') ? 5 : 100;
        $decaySeconds = app()->environment('production') ? 60 : 10;

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);
            throw ValidationException::withMessages([
                'email' => "Demasiados intentos. Por favor, intenta de nuevo en {$seconds} segundos.",
            ]);
        }

        RateLimiter::hit($key, $decaySeconds);

        $this->validate();

        try {
            Password::sendResetLink(['email' => $this->email]);
        } catch (\Exception $e) {
            Log::error('Error sending password reset link', [
                'email' => $this->email,
                'error' => $e->getMessage(),
                'environment' => app()->environment(),
                'trace' => app()->environment('local') ? $e->getTraceAsString() : 'Trace hidden in production',
            ]);
        }

        $this->toastSuccess(__('Si el email existe en nuestro sistema, recibirás un enlace de restablecimiento de contraseña.'));
        $this->email = '';
    }

    #[Layout('layouts.guest')]
    public function render()
    {
        return view('livewire.auth.forgot-password');
    }
}
