<?php

namespace Tests\Feature\Auth;

use App\Livewire\Auth\ChangePasswordRequired;
use App\Livewire\Auth\ForcePasswordReset;
use App\Livewire\Auth\ResetPassword;
use App\Livewire\Profile\Edit;
use App\Livewire\Supervisor\Settings\Index as SupervisorSettings;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

class PasswordChangeRevocationTest extends RevocationTestCase
{
    private const NEW_PASSWORD = 'NuevaClave1!';

    public function test_resetting_the_password_revokes_access(): void
    {
        $user = User::factory()->create(['email' => 'juan@example.com']);
        $bystander = User::factory()->create();
        $this->grantAccess($user);
        $this->grantAccess($bystander);

        Livewire::test(ResetPassword::class, ['token' => Password::createToken($user), 'email' => $user->email])
            ->set('password', self::NEW_PASSWORD)
            ->set('password_confirmation', self::NEW_PASSWORD)
            ->call('resetPassword')
            ->assertHasNoErrors();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertAccessRevoked($user);
        $this->assertAccessKept($bystander);
    }

    public function test_changing_the_password_in_the_profile_keeps_only_the_current_session(): void
    {
        $user = User::factory()->create();
        $this->signInWithAccess($user);

        Livewire::test(Edit::class)
            ->set('current_password', 'password')
            ->set('password', self::NEW_PASSWORD)
            ->set('password_confirmation', self::NEW_PASSWORD)
            ->call('updatePassword')
            ->assertHasNoErrors();

        $this->assertOnlyCurrentSessionSurvives($user);
    }

    public function test_changing_the_password_in_supervisor_settings_keeps_only_the_current_session(): void
    {
        $user = User::factory()->create(['role' => 'supervisor']);
        $this->signInWithAccess($user);

        Livewire::test(SupervisorSettings::class)
            ->set('current_password', 'password')
            ->set('new_password', self::NEW_PASSWORD)
            ->set('confirm_password', self::NEW_PASSWORD)
            ->call('updatePassword')
            ->assertHasNoErrors();

        $this->assertOnlyCurrentSessionSurvives($user);
    }

    public function test_the_required_password_change_keeps_only_the_current_session(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $creator = User::factory()->create();
        WineryViticulturist::create([
            'viticulturist_id' => $user->id,
            'parent_viticulturist_id' => $creator->id,
            'assigned_by' => $creator->id,
            'source' => WineryViticulturist::SOURCE_VITICULTURIST,
        ]);
        $this->signInWithAccess($user);

        Livewire::test(ChangePasswordRequired::class)
            ->set('current_password', 'password')
            ->set('password', self::NEW_PASSWORD)
            ->set('password_confirmation', self::NEW_PASSWORD)
            ->call('changePassword')
            ->assertHasNoErrors();

        $this->assertOnlyCurrentSessionSurvives($user);
    }

    public function test_the_forced_password_reset_revokes_access_and_stays_signed_in(): void
    {
        $user = User::factory()->create(['password_must_reset' => true]);
        $this->actingAs($user);
        $this->grantAccess($user);

        try {
            Livewire::test(ForcePasswordReset::class)
                ->set('current_password', 'password')
                ->set('new_password', self::NEW_PASSWORD)
                ->set('new_password_confirmation', self::NEW_PASSWORD)
                ->call('updatePassword');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Session store not set', $exception->getMessage());
        }

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertAccessRevoked($user);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_current_password_revokes_nothing(): void
    {
        $user = User::factory()->create();
        $this->signInWithAccess($user);

        Livewire::test(Edit::class)
            ->set('current_password', 'incorrecta')
            ->set('password', self::NEW_PASSWORD)
            ->set('password_confirmation', self::NEW_PASSWORD)
            ->call('updatePassword')
            ->assertHasErrors(['current_password']);

        $this->assertAccessKept($user);
    }

    public function test_resetting_the_password_from_the_app_revokes_access(): void
    {
        $user = User::factory()->create();
        $this->grantAccess($user);

        $this->postJson('/api/v1/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'Nueva-Clave-2026!',
            'password_confirmation' => 'Nueva-Clave-2026!',
        ])->assertOk();

        $this->assertAccessRevoked($user);
    }

    public function test_changing_the_password_from_the_app_ends_web_access_and_keeps_that_device(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->grantAccess($user);
        $current = $user->createToken('this-phone')->plainTextToken;

        $this->withToken($current)->postJson('/api/v1/change-password', [
            'current_password' => 'password',
            'password' => 'Nueva-Clave-2026!',
            'password_confirmation' => 'Nueva-Clave-2026!',
        ])->assertOk();

        $this->assertSame(['this-phone'], $user->tokens()->pluck('name')->all());
        $this->assertNotSame('old-remember-token', $user->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser-'.$user->id]);
    }

    private function signInWithAccess(User $user): void
    {
        $this->actingAs($user);
        $this->grantAccess($user);
        $this->storeSession(session()->getId(), $user->id);
    }

    private function assertOnlyCurrentSessionSurvives(User $user): void
    {
        $this->assertAccessRevoked($user);
        $this->assertDatabaseHas('sessions', ['id' => session()->getId(), 'user_id' => $user->id]);
        $this->assertAuthenticatedAs($user);
    }
}
