<?php

namespace Tests\Feature\Accounts;

use App\Livewire\Auth\ClaimAccount;
use App\Livewire\Auth\Register;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use Tests\TestCase;

class AccountActivationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-sintetico-de-activacion';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    public function test_registering_with_the_email_of_a_pending_account_does_not_activate_it(): void
    {
        $account = $this->pending(['email' => 'pendiente@example.com']);

        $this->register('pendiente@example.com')->assertHasErrors(['email']);

        $this->assertUntouched($account);
        $this->assertGuest();
    }

    public function test_registering_with_the_dni_of_a_pending_account_does_not_take_it_over(): void
    {
        $account = $this->pending(['dni' => '12345678A']);

        $this->register('otra@example.com', '12345678A')->assertHasErrors(['dni']);

        $this->assertUntouched($account);
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'otra@example.com']);
    }

    public function test_registering_cannot_recover_a_deactivated_account(): void
    {
        $account = $this->deactivated(['email' => 'fuera@example.com', 'dni' => '12345678A']);

        $this->register('fuera@example.com')->assertHasErrors(['email']);
        $this->register('otra@example.com', '12345678A')->assertHasErrors(['dni']);

        $this->assertUntouched($account);
        $this->assertGuest();
    }

    public function test_a_valid_invitation_activates_a_pending_account_on_the_web(): void
    {
        $account = $this->invited($this->pending(['email' => 'pendiente@example.com']));

        $this->claimOnTheWeb();

        $account->refresh();
        $this->assertTrue($account->can_login);
        $this->assertNull($account->activation_pending_at);
        $this->assertNull($account->invitation_token);
    }

    public function test_an_invitation_does_not_reopen_a_deactivated_account(): void
    {
        $account = $this->deactivated(['email' => 'fuera@example.com']);
        $this->forceInvitation($account);

        Livewire::test(ClaimAccount::class, ['token' => self::TOKEN])->assertSet('tokenValid', false);
        $this->claimThroughApi('fuera@example.com')->assertStatus(422);

        $this->assertFalse($account->fresh()->can_login);
    }

    public function test_a_web_invitation_opened_before_the_deactivation_no_longer_activates(): void
    {
        $account = $this->invited($this->pending(['email' => 'pendiente@example.com']));
        $form = Livewire::test(ClaimAccount::class, ['token' => self::TOKEN])
            ->set('password', 'Password-Sintetica-1')
            ->set('password_confirmation', 'Password-Sintetica-1');

        $account->deactivate();
        $form->call('activate');

        $this->assertFalse($account->fresh()->can_login);
        $this->assertGuest();
    }

    public function test_an_invitation_does_not_activate_an_unclassified_historical_account(): void
    {
        $account = $this->historical(['email' => 'antigua@example.com']);
        $this->forceInvitation($account);

        $this->claimThroughApi('antigua@example.com')->assertStatus(422);

        $this->assertFalse($account->fresh()->can_login);
    }

    public function test_a_valid_invitation_activates_a_pending_account_through_the_api(): void
    {
        $this->invited($this->pending(['email' => 'pendiente@example.com']));

        $this->claimThroughApi('pendiente@example.com')->assertStatus(201);
    }

    public function test_google_on_the_web_activates_only_pending_accounts(): void
    {
        $pending = $this->pending(['email' => 'pendiente@example.com']);
        $this->googleReturns('pendiente@example.com');
        $this->get(route('auth.google.callback'));
        $this->assertTrue($pending->fresh()->can_login);
        auth()->logout();

        foreach ([$this->deactivated(['email' => 'fuera@example.com']), $this->historical(['email' => 'antigua@example.com'])] as $blocked) {
            $this->googleReturns($blocked->email);
            $this->get(route('auth.google.callback'))->assertRedirect(route('login'));
            $this->assertFalse($blocked->fresh()->can_login);
            $this->assertGuest();
        }
    }

    public function test_google_through_the_api_rejects_a_deactivated_account(): void
    {
        $account = $this->deactivated(['email' => 'fuera@example.com']);
        config(['services.google.client_id' => 'cliente-sintetico']);
        Http::fake(['oauth2.googleapis.com/*' => Http::response([
            'iss' => 'accounts.google.com', 'aud' => 'cliente-sintetico', 'exp' => time() + 600,
            'email_verified' => true, 'sub' => 'google-1', 'email' => 'fuera@example.com',
        ])]);

        $this->postJson('/api/v1/auth/google', ['id_token' => 'sintetico'])->assertStatus(403);

        $this->assertFalse($account->fresh()->can_login);
    }

    public function test_resetting_the_password_does_not_restore_access(): void
    {
        $account = $this->deactivated(['email' => 'fuera@example.com']);
        $token = \Illuminate\Support\Facades\Password::createToken($account);

        $this->postJson('/api/v1/reset-password', [
            'token' => $token, 'email' => 'fuera@example.com',
            'password' => 'Password-Sintetica-1', 'password_confirmation' => 'Password-Sintetica-1',
        ]);

        $this->assertFalse($account->fresh()->can_login);
        $this->assertNotNull($account->fresh()->deactivated_at);
    }

    private function register(string $email, ?string $dni = null)
    {
        return Livewire::test(Register::class)
            ->set('role', 'viticulturist')
            ->set('name', 'Persona Sintetica')
            ->set('email', $email)
            ->set('dni', $dni ?? '')
            ->set('password', 'Password-Sintetica-1')
            ->set('password_confirmation', 'Password-Sintetica-1')
            ->call('register');
    }

    private function claimOnTheWeb(): void
    {
        Livewire::test(ClaimAccount::class, ['token' => self::TOKEN])
            ->assertSet('tokenValid', true)
            ->set('password', 'Password-Sintetica-1')
            ->set('password_confirmation', 'Password-Sintetica-1')
            ->call('activate')
            ->assertHasNoErrors();
    }

    private function claimThroughApi(string $email)
    {
        return $this->postJson('/api/v1/claim-account', [
            'token' => self::TOKEN, 'name' => 'Persona Sintetica', 'email' => $email,
            'password' => 'Password-Sintetica-1', 'password_confirmation' => 'Password-Sintetica-1',
        ]);
    }

    private function googleReturns(string $email): void
    {
        $google = (new SocialiteUser)->setRaw(['email_verified' => true])->map(['id' => 'google-'.$email, 'email' => $email, 'name' => 'Persona']);
        Socialite::shouldReceive('driver->user')->once()->andReturn($google);
    }

    private function pending(array $attributes = []): User
    {
        $account = User::factory()->create($attributes + [
            'role' => 'viticulturist', 'can_login' => false, 'email_verified_at' => null,
            'password' => Hash::make('nadie-la-conoce'),
        ]);
        WineryViticulturist::create([
            'winery_id' => User::factory()->winery()->create()->id,
            'viticulturist_id' => $account->id,
            'source' => WineryViticulturist::SOURCE_OWN,
            'assigned_by' => User::factory()->winery()->create()->id,
        ]);

        return $account->fresh();
    }

    private function deactivated(array $attributes = []): User
    {
        $account = User::factory()->create($attributes + ['role' => 'viticulturist', 'can_login' => true]);
        $account->deactivate();

        return $account->fresh();
    }

    private function historical(array $attributes = []): User
    {
        $account = $this->pending($attributes);
        \Illuminate\Support\Facades\DB::table('users')->where('id', $account->id)->update(['activation_pending_at' => null]);

        return $account->fresh();
    }

    private function invited(User $account): User
    {
        $account->update([
            'invitation_token' => hash('sha256', self::TOKEN),
            'invitation_sent_at' => now(),
            'invitation_expires_at' => now()->addDays(7),
        ]);

        return $account;
    }

    private function forceInvitation(User $account): void
    {
        \Illuminate\Support\Facades\DB::table('users')->where('id', $account->id)->update([
            'invitation_token' => hash('sha256', self::TOKEN),
            'invitation_expires_at' => now()->addDays(7),
        ]);
    }

    private function assertUntouched(User $account): void
    {
        $current = $account->fresh();

        $this->assertFalse($current->can_login);
        $this->assertSame($account->email, $current->email);
        $this->assertSame($account->password, $current->password);
        $this->assertEquals($account->email_verified_at, $current->email_verified_at);
    }
}
