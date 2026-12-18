<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Users\Index as AdminUsersIndex;
use App\Livewire\Admin\Users\Show as AdminUsersShow;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AccountDeactivationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        $this->target = $this->makeUser();
    }

    public function test_deactivating_from_the_list_revokes_api_tokens(): void
    {
        $token = $this->target->createToken('mobile')->plainTextToken;

        Livewire::actingAs($this->admin)->test(AdminUsersIndex::class)->call('toggleActive', $this->target->id);

        $this->assertFalse($this->target->fresh()->can_login);
        $this->assertSame(0, $this->target->tokens()->count());
        $this->assertSame(401, $this->apiMe($token));
    }

    public function test_reactivating_does_not_revive_a_token_issued_before_deactivation(): void
    {
        $token = $this->target->createToken('mobile')->plainTextToken;

        $component = Livewire::actingAs($this->admin)->test(AdminUsersIndex::class);
        $component->call('toggleActive', $this->target->id)->call('toggleActive', $this->target->id);

        $this->assertTrue($this->target->fresh()->can_login);
        $this->assertSame(401, $this->apiMe($token));
    }

    public function test_deactivating_from_the_detail_revokes_api_tokens(): void
    {
        $this->target->createToken('mobile');
        $this->target->createToken('tablet');

        Livewire::actingAs($this->admin)->test(AdminUsersShow::class, ['user' => $this->target])->call('toggleActive');

        $this->assertFalse($this->target->fresh()->can_login);
        $this->assertSame(0, $this->target->tokens()->count());
    }

    public function test_bulk_deactivation_revokes_only_selected_users_tokens(): void
    {
        $other = $this->makeUser();
        $unselected = $this->makeUser();
        $this->target->createToken('a');
        $other->createToken('b');
        $unselected->createToken('c');
        $this->admin->createToken('admin');

        Livewire::actingAs($this->admin)->test(AdminUsersIndex::class)
            ->set('selectedUsers', [$this->target->id, $other->id, $this->admin->id])
            ->call('bulkDeactivate');

        $this->assertSame(0, $this->target->tokens()->count());
        $this->assertSame(0, $other->tokens()->count());
        $this->assertSame(1, $unselected->tokens()->count());
        $this->assertSame(1, $this->admin->tokens()->count());
        $this->assertTrue($this->admin->fresh()->can_login);
    }

    public function test_activating_an_account_does_not_touch_tokens(): void
    {
        $this->target->forceFill(['can_login' => false])->save();
        $this->target->createToken('kept');

        Livewire::actingAs($this->admin)->test(AdminUsersIndex::class)->call('toggleActive', $this->target->id);

        $this->assertTrue($this->target->fresh()->can_login);
        $this->assertSame(1, $this->target->tokens()->count());
    }

    public function test_deactivation_audit_records_how_many_tokens_were_revoked(): void
    {
        $this->target->createToken('a');
        $this->target->createToken('b');

        Livewire::actingAs($this->admin)->test(AdminUsersIndex::class)->call('toggleActive', $this->target->id);

        $event = SecurityEvent::where('event', 'user_account_toggled')->firstOrFail();
        $this->assertSame(2, $event->context['tokens_revoked'] ?? null);
    }

    public function test_read_only_admin_cannot_deactivate_or_revoke(): void
    {
        $readOnly = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => true]);
        $this->target->createToken('mobile');

        Livewire::actingAs($readOnly)->test(AdminUsersIndex::class)->call('toggleActive', $this->target->id);

        $this->assertTrue($this->target->fresh()->can_login);
        $this->assertSame(1, $this->target->tokens()->count());
    }

    public function test_a_token_presented_while_deactivated_is_rejected_and_deleted(): void
    {
        $token = $this->target->createToken('mobile')->plainTextToken;
        $this->target->forceFill(['can_login' => false])->save();

        $this->assertSame(403, $this->apiMe($token));
        $this->assertSame(0, $this->target->tokens()->count());
    }

    public function test_api_deactivation_revokes_tokens_and_audits_the_count(): void
    {
        $this->target->createToken('a');
        $this->target->createToken('b');
        $adminToken = $this->admin->createToken('admin')->plainTextToken;

        $this->withToken($adminToken)->postJson('/api/v1/admin/users/'.$this->target->id.'/deactivate')->assertOk();

        $this->assertFalse($this->target->fresh()->can_login);
        $this->assertSame(0, $this->target->tokens()->count());
        $this->assertSame(2, SecurityEvent::where('event', 'admin_user_deactivated')->firstOrFail()->context['tokens_revoked']);
    }

    private function makeUser(string $role = 'viticulturist'): User
    {
        return User::factory()->create(['role' => $role, 'email_verified_at' => now(), 'can_login' => true, 'is_beta_user' => false]);
    }

    private function apiMe(string $token): int
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/v1/me')->getStatusCode();
    }
}
