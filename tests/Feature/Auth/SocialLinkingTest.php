<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

class SocialLinkingTest extends RevocationTestCase
{
    private const EMAIL = 'victima@example.com';

    public function test_google_on_the_web_takes_over_an_unverified_account(): void
    {
        $user = $this->account(verified: false);
        $this->googleReturns(true);

        $this->get(route('auth.google.callback'));

        $this->assertClaimedByTheEmailOwner($user);
        $this->assertSame('google-sub', $user->fresh()->google_id);
        $this->assertAuthenticatedAs($user);
    }

    public function test_google_on_the_web_keeps_the_password_of_a_verified_account(): void
    {
        $user = $this->account(verified: true);
        $this->googleReturns(true);

        $this->get(route('auth.google.callback'));

        $this->assertKeptByItsOwner($user);
        $this->assertSame('google-sub', $user->fresh()->google_id);
    }

    public function test_google_on_the_web_does_not_link_an_unverified_account_without_a_verified_email(): void
    {
        $user = $this->account(verified: false);
        $this->googleReturns(false);

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));

        $this->assertKeptByItsOwner($user);
        $this->assertNull($user->fresh()->google_id);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertGuest();
    }

    public function test_google_on_the_web_does_not_link_a_verified_account_without_a_verified_email(): void
    {
        $user = $this->account(verified: true);
        $this->googleReturns(false);

        $this->get(route('auth.google.callback'))->assertRedirect(route('login'));

        $this->assertKeptByItsOwner($user);
        $this->assertNull($user->fresh()->google_id);
        $this->assertGuest();
    }

    public function test_google_through_the_api_takes_over_an_unverified_account(): void
    {
        $user = $this->account(verified: false);
        $this->fakeGoogleToken();

        $this->postJson('/api/v1/auth/google', ['id_token' => 'x', 'device_name' => 'nuevo'])->assertOk();

        $this->assertTrue($this->passwordWasReplaced($user));
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertNotSame('old-remember-token', $user->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser-'.$user->id]);
        $this->assertSame(['nuevo'], $user->tokens()->pluck('name')->all());
    }

    public function test_google_through_the_api_keeps_the_password_of_a_verified_account(): void
    {
        $user = $this->account(verified: true);
        $this->fakeGoogleToken();

        $this->postJson('/api/v1/auth/google', ['id_token' => 'x', 'device_name' => 'nuevo'])->assertOk();

        $this->assertFalse($this->passwordWasReplaced($user));
        $this->assertEqualsCanonicalizing(['old-phone', 'nuevo'], $user->tokens()->pluck('name')->all());
    }

    public function test_apple_takes_over_an_unverified_account_and_drops_other_provider_links(): void
    {
        $user = $this->account(verified: false);
        $user->forceFill(['google_id' => 'google-del-intruso'])->save();

        $this->postJson('/api/v1/auth/apple', [
            'identity_token' => $this->appleToken(['email_verified' => 'true']), 'device_name' => 'nuevo',
        ])->assertOk();

        $this->assertTrue($this->passwordWasReplaced($user));
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame('apple-sub', $user->fresh()->apple_id);
        $this->assertNull($user->fresh()->google_id);
        $this->assertSame(['nuevo'], $user->tokens()->pluck('name')->all());
        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser-'.$user->id]);
    }

    public function test_apple_keeps_the_password_of_a_verified_account(): void
    {
        $user = $this->account(verified: true);

        $this->postJson('/api/v1/auth/apple', [
            'identity_token' => $this->appleToken(['email_verified' => true]), 'device_name' => 'nuevo',
        ])->assertOk();

        $this->assertFalse($this->passwordWasReplaced($user));
        $this->assertSame('apple-sub', $user->fresh()->apple_id);
        $this->assertEqualsCanonicalizing(['old-phone', 'nuevo'], $user->tokens()->pluck('name')->all());
    }

    public function test_apple_does_not_link_an_unverified_account_without_a_verified_email(): void
    {
        $user = $this->account(verified: false);

        $this->postJson('/api/v1/auth/apple', ['identity_token' => $this->appleToken([])])->assertStatus(422);

        $this->assertKeptByItsOwner($user);
        $this->assertNull($user->fresh()->apple_id);
    }

    private function account(bool $verified): User
    {
        $user = User::factory()->create([
            'email' => self::EMAIL,
            'role' => 'winery',
            'email_verified_at' => $verified ? now() : null,
        ]);
        $this->grantAccess($user);

        return $user;
    }

    private function passwordWasReplaced(User $user): bool
    {
        return ! Hash::check('password', $user->fresh()->password);
    }

    private function assertClaimedByTheEmailOwner(User $user): void
    {
        $this->assertTrue($this->passwordWasReplaced($user));
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertAccessRevoked($user);
    }

    private function assertKeptByItsOwner(User $user): void
    {
        $this->assertFalse($this->passwordWasReplaced($user));
        $this->assertSame(1, $user->tokens()->count());
        $this->assertDatabaseHas('sessions', ['id' => 'other-browser-'.$user->id]);
    }

    private function googleReturns(bool $emailVerified): void
    {
        $google = (new SocialiteUser)->setRaw(['email_verified' => $emailVerified])
            ->map(['id' => 'google-sub', 'name' => 'Persona', 'email' => self::EMAIL]);

        Socialite::shouldReceive('driver->user')->andReturn($google);
    }

    private function fakeGoogleToken(): void
    {
        config(['services.google.client_id' => 'client-123']);
        Http::fake(['oauth2.googleapis.com/*' => Http::response([
            'iss' => 'accounts.google.com', 'aud' => 'client-123', 'exp' => time() + 600,
            'email_verified' => 'true', 'sub' => 'google-sub', 'email' => self::EMAIL,
        ])]);
    }

    private function appleToken(array $claims): string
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
            'sub' => 'apple-sub',
            'email' => self::EMAIL,
            'iat' => time(),
            'exp' => time() + 600,
        ] + $claims, $privateKey, 'RS256', 'test-key');
    }
}
