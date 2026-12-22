<?php

namespace Tests\Feature\Auth;

use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\ResetPassword;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use Tests\TestCase;

class PasswordResetPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_answers_the_same_for_registered_and_unknown_emails(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'registrado@example.com']);

        $registered = $this->requestLink('registrado@example.com');
        $throttled = $this->requestLink('registrado@example.com');
        $unknown = $this->requestLink('desconocido@example.com');

        $this->assertNotEmpty($unknown);
        $this->assertSame($unknown, $registered);
        $this->assertSame($unknown, $throttled);
    }

    public function test_reset_screen_answers_the_same_for_registered_and_unknown_emails(): void
    {
        $requested = User::factory()->create(['email' => 'pedido@example.com']);
        Password::createToken($requested);
        User::factory()->create(['email' => 'sinpedido@example.com']);
        $expired = User::factory()->create(['email' => 'caducado@example.com']);
        Password::createToken($expired);
        \DB::table('password_reset_tokens')->where('email', $expired->email)->update(['created_at' => now()->subDays(3)]);

        $unknown = $this->openResetScreen('desconocido@example.com');

        foreach (['pedido@example.com', 'sinpedido@example.com', 'caducado@example.com'] as $email) {
            $this->assertSame($unknown, $this->openResetScreen($email), $email);
        }
    }

    private function requestLink(string $email): array
    {
        $component = Livewire::test(ForgotPassword::class)
            ->set('email', $email)
            ->call('sendResetLink')
            ->assertSet('email', '');

        return data_get($component->effects, 'dispatches', []);
    }

    private function openResetScreen(string $email): array
    {
        $component = Livewire::test(ResetPassword::class, ['token' => 'token-ajeno', 'email' => $email]);

        return [
            'valid' => $component->get('tokenValid'),
            'redirect' => data_get($component->effects, 'redirect'),
            'dispatches' => data_get($component->effects, 'dispatches', []),
        ];
    }
}
