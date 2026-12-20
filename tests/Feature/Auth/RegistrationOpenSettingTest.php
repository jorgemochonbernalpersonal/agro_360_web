<?php

namespace Tests\Feature\Auth;

use App\Livewire\Admin\Users\Index as AdminUsersIndex;
use App\Livewire\Auth\Register;
use App\Models\AppSetting;
use App\Models\User;
use Firebase\JWT\JWT;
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
        $ghost = User::factory()->create([
            'email' => 'fantasma@example.com',
            'role' => User::ROLE_VITICULTURIST,
            'can_login' => false,
            'email_verified_at' => null,
            'invitation_token' => hash('sha256', 'token-sintetico'),
            'invitation_expires_at' => now()->addDay(),
        ]);

        $this->postJson('/api/v1/claim-account', [
            'token' => 'token-sintetico',
            'name' => 'Viticultor Invitado',
            'email' => 'fantasma@example.com',
            'password' => 'Password-Sintetica-1',
            'password_confirmation' => 'Password-Sintetica-1',
        ])->assertCreated();

        $this->assertTrue((bool) $ghost->fresh()->can_login);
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

    public function test_api_apple_does_not_create_accounts_when_closed_but_existing_users_log_in(): void
    {
        $this->closeRegistration();
        $token = $this->appleIdentityToken('apple@example.com');

        $this->postJson('/api/v1/auth/apple', ['identity_token' => $token])->assertStatus(403);
        $this->assertDatabaseMissing('users', ['email' => 'apple@example.com']);

        User::factory()->create(['email' => 'apple@example.com', 'role' => 'winery', 'can_login' => true, 'email_verified_at' => now()]);

        $this->postJson('/api/v1/auth/apple', ['identity_token' => $token])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_api_apple_creates_the_account_when_open(): void
    {
        $token = $this->appleIdentityToken('nueva-apple@example.com');

        $this->postJson('/api/v1/auth/apple', ['identity_token' => $token])->assertOk();

        $this->assertDatabaseHas('users', ['email' => 'nueva-apple@example.com']);
    }

    private function appleIdentityToken(string $email): string
    {
        $opensslConfig = tempnam(sys_get_temp_dir(), 'ssl');
        file_put_contents($opensslConfig, "[req]\ndistinguished_name=dn\n[dn]\n");
        $config = ['config' => $opensslConfig, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $key = openssl_pkey_new($config);
        $this->assertNotFalse($key, 'OpenSSL could not create a test key');
        openssl_pkey_export($key, $privateKey, null, $config);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        unlink($opensslConfig);
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

        config(['services.apple.bundle_id' => 'com.example.test']);
        Http::preventStrayRequests();
        Http::fake(['appleid.apple.com/auth/keys' => Http::response(['keys' => [[
            'kty' => 'RSA', 'kid' => 'test-key', 'use' => 'sig', 'alg' => 'RS256',
            'n' => $encode($rsa['n']), 'e' => $encode($rsa['e']),
        ]]])]);

        return JWT::encode([
            'iss' => 'https://appleid.apple.com',
            'aud' => 'com.example.test',
            'sub' => 'apple-'.$email,
            'email' => $email,
            'iat' => time(),
            'exp' => time() + 600,
        ], $privateKey, 'RS256', 'test-key');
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
