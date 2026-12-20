<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeactivatedAccountLivewireTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_admin_can_still_run_livewire_actions(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        $target = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true]);

        $snapshot = $this->openUsersPage($admin);

        $this->livewireCall($snapshot, 'toggleActive', [$target->id])->assertOk();

        $this->assertFalse($target->fresh()->can_login);
    }

    public function test_livewire_action_is_rejected_after_the_account_is_deactivated(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        $target = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true]);

        $snapshot = $this->openUsersPage($admin);

        $admin->forceFill(['can_login' => false])->save();

        $response = $this->livewireCall($snapshot, 'toggleActive', [$target->id]);

        $response->assertRedirect(route('login'));
        $this->assertTrue($target->fresh()->can_login);
    }

    public function test_api_tokens_are_revoked_when_a_deactivated_account_hits_livewire(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        $admin->createToken('mobile');

        $snapshot = $this->openUsersPage($admin);
        $admin->forceFill(['can_login' => false])->save();

        $this->livewireCall($snapshot, '$refresh');

        $this->assertSame(0, $admin->tokens()->count());
    }

    public function test_session_is_closed_when_a_deactivated_account_hits_livewire(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);

        $snapshot = $this->openUsersPage($admin);
        $admin->forceFill(['can_login' => false])->save();

        $this->livewireCall($snapshot, '$refresh');

        $this->assertGuest();
    }

    public function test_impersonation_session_keeps_working_on_a_deactivated_account(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        $target = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true]);

        $snapshot = $this->openUsersPage($admin);
        $admin->forceFill(['can_login' => false])->save();

        $this->withSession(['impersonating' => true])->livewireCall($snapshot, 'toggleActive', [$target->id])->assertOk();

        $this->assertFalse($target->fresh()->can_login);
    }

    private function snapshotOf(string $html, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

        foreach ($matches[1] as $raw) {
            $decoded = html_entity_decode($raw, ENT_QUOTES);
            $data = json_decode($decoded, true);

            if (($data['memo']['name'] ?? null) === $component) {
                return $decoded;
            }
        }

        $this->fail("Snapshot de {$component} no encontrado");
    }

    private function livewireCall(string $snapshot, string $method, array $params = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
            ]],
        ], ['X-Livewire' => 'true']);
    }

    private function openUsersPage(User $admin): string
    {
        $html = $this->actingAs($admin)->get('/admin/users')->assertOk()->getContent();

        return $this->snapshotOf($html, 'admin.users');
    }
}
