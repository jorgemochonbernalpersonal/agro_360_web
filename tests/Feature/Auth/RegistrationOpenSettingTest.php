<?php

namespace Tests\Feature\Auth;

use App\Livewire\Admin\Users\Index as AdminUsersIndex;
use App\Livewire\Auth\Register;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class RegistrationOpenSettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_web_registration_is_open_by_default(): void
    {
        $this->registerNewWinery()->assertHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'nueva@example.com']);
    }

    public function test_web_registration_creates_nothing_when_closed(): void
    {
        $this->closeRegistration();

        $this->registerNewWinery()->assertHasErrors(['email' => __('El registro de nuevas cuentas está cerrado temporalmente.')]);

        $this->assertDatabaseMissing('users', ['email' => 'nueva@example.com']);
        $this->assertGuest();
    }

    public function test_the_register_page_tells_visitors_when_it_is_closed(): void
    {
        $this->closeRegistration();

        Livewire::test(Register::class)->assertSee(__('El registro de nuevas cuentas está cerrado'));
    }

    public function test_the_register_page_shows_no_notice_when_open(): void
    {
        Livewire::test(Register::class)->assertDontSee(__('El registro de nuevas cuentas está cerrado'));
    }

    public function test_an_invited_ghost_can_still_activate_the_account_when_closed(): void
    {
        $this->closeRegistration();
        User::factory()->create([
            'email' => 'fantasma@example.com',
            'role' => User::ROLE_VITICULTURIST,
            'can_login' => false,
            'email_verified_at' => null,
        ]);

        Livewire::test(Register::class)
            ->set('name', 'Viticultor Invitado')
            ->set('email', 'fantasma@example.com')
            ->set('password', 'password123')
            ->set('password_confirmation', 'password123')
            ->set('role', 'viticulturist')
            ->call('register')
            ->assertHasNoErrors();

        $this->assertTrue((bool) User::where('email', 'fantasma@example.com')->value('can_login'));
    }

    public function test_an_admin_can_still_create_users_when_closed(): void
    {
        $this->closeRegistration();
        $admin = User::factory()->create(['role' => 'admin', 'can_login' => true, 'email_verified_at' => now()]);

        Livewire::actingAs($admin)->test(AdminUsersIndex::class)
            ->set('createName', 'Creada por admin')
            ->set('createEmail', 'creada@example.com')
            ->set('createPassword', 'password123')
            ->set('createRole', 'winery')
            ->call('createUser');

        $this->assertDatabaseHas('users', ['email' => 'creada@example.com']);
    }

    public function test_api_registration_is_refused_when_closed(): void
    {
        $this->closeRegistration();

        $this->postJson('/api/v1/register', $this->apiPayload())->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'api@example.com']);
    }

    public function test_api_google_does_not_create_accounts_when_closed_but_existing_users_log_in(): void
    {
        $this->closeRegistration();
        config(['services.google.client_id' => 'client-123']);
        Http::fake(['oauth2.googleapis.com/*' => Http::response([
            'iss' => 'accounts.google.com',
            'exp' => time() + 600,
            'email_verified' => 'true',
            'aud' => 'client-123',
            'sub' => 'g-1',
            'email' => 'google@example.com',
            'name' => 'Google User',
        ])]);

        $this->postJson('/api/v1/auth/google', ['id_token' => 'x'])->assertStatus(403);
        $this->assertDatabaseMissing('users', ['email' => 'google@example.com']);

        User::factory()->create(['email' => 'google@example.com', 'role' => 'winery', 'can_login' => true, 'email_verified_at' => now()]);

        $this->postJson('/api/v1/auth/google', ['id_token' => 'x'])->assertOk()->assertJsonStructure(['token']);
    }

    private function closeRegistration(): void
    {
        AppSetting::set('registration_open', '0');
    }

    private function registerNewWinery()
    {
        return Livewire::test(Register::class)
            ->set('name', 'Bodega Nueva')
            ->set('email', 'nueva@example.com')
            ->set('password', 'password123')
            ->set('password_confirmation', 'password123')
            ->set('role', 'winery')
            ->call('register');
    }

    private function apiPayload(): array
    {
        return [
            'name' => 'Api User',
            'email' => 'api@example.com',
            'password' => 'Abcdefgh12',
            'password_confirmation' => 'Abcdefgh12',
            'role' => 'winery',
        ];
    }
}
