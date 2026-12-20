<?php

namespace Tests\Feature\Auth;

use App\Livewire\Admin\Settings\Index as SettingsIndex;
use App\Livewire\Admin\Users\Index as AdminUsersIndex;
use App\Livewire\Auth\Register;
use App\Livewire\Profile\Edit;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Security\PasswordPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class PasswordPolicySettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_defaults_keep_the_current_behaviour(): void
    {
        $this->assertSame(8, $this->policy()->minLength());
        $this->assertFalse($this->policy()->requiresStrong());
        $this->assertTrue($this->accepts($this->policy()->rule(), 'abcdefgh'));
        $this->assertFalse($this->accepts($this->policy()->rule(), 'abcdefg'));
    }

    public function test_a_stored_value_below_the_floor_never_lowers_security(): void
    {
        AppSetting::set('password_min_length', '6');

        $this->assertSame(8, $this->policy()->minLength());
        $this->assertFalse($this->accepts($this->policy()->rule(), 'abcdefg'));
    }

    public function test_a_longer_minimum_is_enforced_everywhere_the_defaults_are_used(): void
    {
        AppSetting::set('password_min_length', '12');

        $this->assertFalse($this->accepts(\Illuminate\Validation\Rules\Password::defaults(), 'abcdefghijk'));
        $this->assertTrue($this->accepts(\Illuminate\Validation\Rules\Password::defaults(), 'abcdefghijkl'));
    }

    public function test_strong_mode_requires_mixed_case_numbers_and_symbols(): void
    {
        AppSetting::set('require_strong_password', '1');

        $rule = $this->policy()->rule();

        $this->assertFalse($this->accepts($rule, 'passwordpassword'));
        $this->assertFalse($this->accepts($rule, 'Password12345678'));
        $this->assertTrue($this->accepts($rule, 'Password1234!abc'));
    }

    public function test_the_api_rule_is_never_weaker_than_before(): void
    {
        $rule = $this->policy()->rule(10, true);

        $this->assertFalse($this->accepts($rule, 'abcdefghijk'));
        $this->assertTrue($this->accepts($rule, 'Abcdefghi1'));
        $this->assertFalse($this->accepts($rule, 'abcdefghi1'));

        AppSetting::set('password_min_length', '14');
        $this->assertFalse($this->accepts($this->policy()->rule(10, true), 'Abcdefghi1'));
    }

    public function test_public_registration_uses_the_configured_policy(): void
    {
        AppSetting::set('password_min_length', '12');

        Livewire::test(Register::class)
            ->set('name', 'Bodega')
            ->set('email', 'b@example.com')
            ->set('password', 'password123')
            ->set('password_confirmation', 'password123')
            ->set('role', 'winery')
            ->call('register')
            ->assertHasErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'b@example.com']);
    }

    public function test_changing_the_password_from_the_profile_uses_the_configured_policy(): void
    {
        AppSetting::set('require_strong_password', '1');
        $user = User::factory()->create(['password' => Hash::make('OldPassword1!'), 'email_verified_at' => now(), 'can_login' => true]);

        Livewire::actingAs($user)->test(Edit::class)
            ->set('current_password', 'OldPassword1!')
            ->set('password', 'password123')
            ->set('password_confirmation', 'password123')
            ->call('updatePassword')
            ->assertHasErrors('password');

        $this->assertTrue(Hash::check('OldPassword1!', $user->fresh()->password));
    }

    public function test_admin_user_creation_uses_the_configured_policy(): void
    {
        AppSetting::set('password_min_length', '12');
        $admin = User::factory()->create(['role' => 'admin', 'can_login' => true, 'email_verified_at' => now()]);

        Livewire::actingAs($admin)->test(AdminUsersIndex::class)
            ->set('createName', 'Nuevo')
            ->set('createEmail', 'nuevo@example.com')
            ->set('createPassword', 'password123')
            ->set('createRole', 'winery')
            ->call('createUser')
            ->assertHasErrors('createPassword');

        $this->assertDatabaseMissing('users', ['email' => 'nuevo@example.com']);
    }

    public function test_the_api_change_password_endpoint_uses_the_central_rule(): void
    {
        AppSetting::set('password_min_length', '16');
        $user = User::factory()->create(['password' => Hash::make('OldPassword1'), 'email_verified_at' => now(), 'can_login' => true]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/change-password', [
            'current_password' => 'OldPassword1',
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('OldPassword1', $user->fresh()->password));
    }

    public function test_saving_the_policy_does_not_touch_existing_passwords_or_force_changes(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'can_login' => true, 'email_verified_at' => now(), 'is_readonly_admin' => false]);
        $weak = User::factory()->create(['password' => Hash::make('abc'), 'password_must_reset' => false]);
        $hash = $weak->password;

        Livewire::actingAs($admin)->test(SettingsIndex::class)
            ->set('password_min_length', 20)
            ->set('require_strong_password', true)
            ->call('saveSecurity')
            ->assertHasNoErrors();

        $weak->refresh();
        $this->assertSame($hash, $weak->password);
        $this->assertFalse((bool) $weak->password_must_reset);
    }

    public function test_the_settings_form_rejects_a_minimum_below_the_floor(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'can_login' => true, 'email_verified_at' => now(), 'is_readonly_admin' => false]);

        Livewire::actingAs($admin)->test(SettingsIndex::class)
            ->set('password_min_length', 7)
            ->call('saveSecurity')
            ->assertHasErrors('password_min_length');
    }

    public function test_the_admin_api_rejects_a_minimum_below_the_floor(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'can_login' => true, 'email_verified_at' => now(), 'is_readonly_admin' => false]);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson('/api/v1/admin/settings', ['password_min_length' => 7])->assertStatus(422);
        $this->putJson('/api/v1/admin/settings', ['password_min_length' => 10])->assertOk();
    }

    public function test_requirements_describe_the_effective_policy(): void
    {
        $this->assertSame(['Mínimo 8 caracteres'], $this->policy()->requirements());
        $this->assertSame('Mínimo 8 caracteres', $this->policy()->hint());

        AppSetting::set('password_min_length', '12');
        AppSetting::set('require_strong_password', '1');

        $this->assertSame(
            ['Mínimo 12 caracteres', 'Mayúsculas y minúsculas', 'Al menos un número', 'Al menos un símbolo'],
            $this->policy()->requirements()
        );
        $this->assertSame('Mínimo 12 caracteres, Mayúsculas y minúsculas, Al menos un número, Al menos un símbolo', $this->policy()->hint());
    }

    public function test_a_stored_value_below_the_floor_is_never_advertised(): void
    {
        AppSetting::set('password_min_length', '3');

        $this->assertSame('Mínimo 8 caracteres', $this->policy()->hint());
    }

    public function test_forms_show_the_effective_minimum_instead_of_a_fixed_text(): void
    {
        AppSetting::set('password_min_length', '14');

        Livewire::test(Register::class)->assertSeeHtml('Mínimo 14 caracteres')->assertDontSeeHtml('Mínimo 8 caracteres');

        $admin = User::factory()->create(['role' => 'admin', 'can_login' => true, 'email_verified_at' => now(), 'is_readonly_admin' => false]);
        Livewire::actingAs($admin)->test(AdminUsersIndex::class)->assertSeeHtml('Mínimo 14 caracteres');
        Livewire::actingAs($admin)->test(Edit::class)->set('activeTab', 'password')->assertSeeHtml('Mínimo 14 caracteres');
    }

    public function test_profile_requirements_do_not_promise_rules_that_are_not_enforced(): void
    {
        $user = User::factory()->create(['role' => 'viticulturist', 'can_login' => true, 'email_verified_at' => now()]);

        Livewire::actingAs($user)->test(Edit::class)->set('activeTab', 'password')
            ->assertDontSee('Al menos una letra mayúscula');

        AppSetting::set('require_strong_password', '1');

        Livewire::actingAs($user)->test(Edit::class)->set('activeTab', 'password')
            ->assertSee('Mayúsculas y minúsculas')
            ->assertSee('Al menos un símbolo');
    }

    public function test_the_too_short_message_names_the_effective_minimum(): void
    {
        AppSetting::set('password_min_length', '12');

        Livewire::test(Register::class)
            ->set('password', 'Corta1!a')
            ->set('password_confirmation', 'Corta1!a')
            ->call('register')
            ->assertSee('al menos 12 caracteres');
    }

    private function accepts(object|array|string $rule, string $password): bool
    {
        return Validator::make(['p' => $password], ['p' => $rule])->passes();
    }

    private function policy(): PasswordPolicy
    {
        return app(PasswordPolicy::class);
    }
}
