<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Users\Index as AdminUsersIndex;
use App\Livewire\Admin\Users\Show as AdminUsersShow;
use App\Models\User;
use App\Services\Admin\UserDeactivationGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminDeactivationPolicyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin');
    }

    public function test_api_cannot_deactivate_another_admin(): void
    {
        $other = $this->makeUser('admin');
        $token = $this->admin->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/admin/users/'.$other->id.'/deactivate')->assertStatus(422);

        $this->assertTrue($other->fresh()->can_login);
    }

    public function test_api_cannot_deactivate_itself(): void
    {
        $token = $this->admin->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/admin/users/'.$this->admin->id.'/deactivate')->assertStatus(422);

        $this->assertTrue($this->admin->fresh()->can_login);
    }

    public function test_api_still_deactivates_a_regular_user(): void
    {
        $target = $this->makeUser('viticulturist');
        $token = $this->admin->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/admin/users/'.$target->id.'/deactivate')->assertOk();

        $this->assertFalse($target->fresh()->can_login);
    }

    public function test_api_can_still_reactivate_an_inactive_admin(): void
    {
        $inactive = $this->makeUser('admin');
        $inactive->update(['can_login' => false]);
        $token = $this->admin->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/admin/users/'.$inactive->id.'/activate')->assertOk();

        $this->assertTrue($inactive->fresh()->can_login);
    }

    public function test_platform_keeps_an_active_admin_after_every_deactivation_attempt(): void
    {
        $other = $this->makeUser('admin');
        $token = $this->admin->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/admin/users/'.$other->id.'/deactivate');
        $this->withToken($token)->postJson('/api/v1/admin/users/'.$this->admin->id.'/deactivate');

        $this->assertSame(2, User::where('role', 'admin')->where('can_login', true)->count());
    }

    public function test_web_policy_is_unchanged_for_self_and_other_admins(): void
    {
        $other = $this->makeUser('admin');

        Livewire::actingAs($this->admin)->test(AdminUsersIndex::class)
            ->call('toggleActive', $other->id)
            ->call('toggleActive', $this->admin->id);

        $this->assertTrue($other->fresh()->can_login);
        $this->assertTrue($this->admin->fresh()->can_login);
    }

    public function test_guard_reports_the_reason_for_each_blocked_target(): void
    {
        $guard = new UserDeactivationGuard;
        $regular = $this->makeUser('winery');

        $this->assertNull($guard->blockReason($this->admin, $regular));
        $this->assertNotNull($guard->blockReason($this->admin, $this->admin));
        $this->assertNotNull($guard->blockReason($this->admin, $this->makeUser('admin')));
    }

    public function test_blocked_deactivation_returns_the_reason_and_keeps_tokens(): void
    {
        $other = $this->makeUser('admin');
        $other->createToken('keep');
        $token = $this->admin->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/admin/users/'.$other->id.'/deactivate')
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'No puedes desactivar a otro administrador.']);

        $this->assertSame(1, $other->tokens()->count());
    }

    public function test_read_only_admin_cannot_deactivate_through_the_api(): void
    {
        $readOnly = $this->makeUser('admin');
        $readOnly->forceFill(['is_readonly_admin' => true])->save();
        $target = $this->makeUser('viticulturist');
        $token = $readOnly->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/admin/users/'.$target->id.'/deactivate')->assertStatus(403);

        $this->assertTrue($target->fresh()->can_login);
    }

    public function test_api_cannot_remove_the_admin_role_even_from_itself(): void
    {
        $token = $this->admin->createToken('t')->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/admin/users/'.$this->admin->id, ['role' => 'winery'])->assertStatus(422);

        $this->assertSame('admin', $this->admin->fresh()->role);
    }

    public function test_api_can_still_change_the_role_of_a_regular_user(): void
    {
        $target = $this->makeUser('viticulturist');
        $token = $this->admin->createToken('t')->plainTextToken;

        $this->withToken($token)->putJson('/api/v1/admin/users/'.$target->id, ['role' => 'winery'])->assertOk();

        $this->assertSame('winery', $target->fresh()->role);
    }

    public function test_web_cannot_remove_the_admin_role(): void
    {
        Livewire::actingAs($this->admin)->test(AdminUsersShow::class, ['user' => $this->admin])
            ->set('editName', $this->admin->name)
            ->set('editEmail', $this->admin->email)
            ->set('editRole', 'winery')
            ->call('saveUser');

        $this->assertSame('admin', $this->admin->fresh()->role);
    }

    public function test_bulk_deactivation_skips_admins(): void
    {
        $other = $this->makeUser('admin');
        $regular = $this->makeUser('winery');

        Livewire::actingAs($this->admin)->test(AdminUsersIndex::class)
            ->set('selectedUsers', [$other->id, $this->admin->id, $regular->id])
            ->call('bulkDeactivate');

        $this->assertTrue($other->fresh()->can_login);
        $this->assertTrue($this->admin->fresh()->can_login);
        $this->assertFalse($regular->fresh()->can_login);
    }

    private function makeUser(string $role): User
    {
        return User::factory()->create(['role' => $role, 'email_verified_at' => now(), 'can_login' => true]);
    }
}
