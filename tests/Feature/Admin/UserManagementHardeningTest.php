<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Users\Index as AdminUsersIndex;
use App\Livewire\Admin\Users\Show as AdminUsersShow;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserManagementHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $winery;

    private User $viticulturist;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        $this->winery = User::factory()->create(['role' => 'winery', 'email_verified_at' => now(), 'can_login' => true, 'is_beta_user' => false]);
        $this->viticulturist = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true]);
    }

    public function test_admin_cannot_deactivate_themselves_from_the_list(): void
    {
        Livewire::actingAs($this->admin)
            ->test(AdminUsersIndex::class)
            ->call('toggleActive', $this->admin->id);

        $this->assertTrue($this->admin->fresh()->can_login);
        $this->assertSame(0, SecurityEvent::where('event', 'user_account_toggled')->count());
    }

    public function test_admin_cannot_deactivate_themselves_from_their_profile(): void
    {
        Livewire::actingAs($this->admin)
            ->test(AdminUsersShow::class, ['user' => $this->admin])
            ->call('toggleActive');

        $this->assertTrue($this->admin->fresh()->can_login);
    }

    public function test_bulk_enable_beta_with_invalid_date_changes_nothing_and_does_not_crash(): void
    {
        Livewire::actingAs($this->admin)
            ->test(AdminUsersIndex::class)
            ->set('betaEndsAt', 'no-es-una-fecha')
            ->set('selectedUsers', [$this->winery->id])
            ->call('bulkEnableBeta')
            ->assertHasNoErrors();

        $this->assertFalse($this->winery->fresh()->is_beta_user);
    }

    public function test_enabling_beta_with_a_past_date_changes_nothing(): void
    {
        $past = now()->subDay()->toDateString();

        Livewire::actingAs($this->admin)
            ->test(AdminUsersIndex::class)
            ->set('betaEndsAt', $past)
            ->set('selectedUsers', [$this->winery->id])
            ->call('bulkEnableBeta');

        Livewire::actingAs($this->admin)
            ->test(AdminUsersIndex::class)
            ->set('betaEndsAt', $past)
            ->call('toggleBeta', $this->winery->id);

        $this->assertFalse($this->winery->fresh()->is_beta_user);
        $this->assertNull($this->winery->fresh()->beta_ends_at);
    }

    public function test_enabling_beta_with_today_or_a_future_date_still_works(): void
    {
        Livewire::actingAs($this->admin)
            ->test(AdminUsersIndex::class)
            ->set('betaEndsAt', now()->toDateString())
            ->call('toggleBeta', $this->winery->id);

        $this->assertTrue($this->winery->fresh()->is_beta_user);
    }

    public function test_toggle_beta_with_invalid_date_changes_nothing_and_does_not_crash(): void
    {
        Livewire::actingAs($this->admin)
            ->test(AdminUsersIndex::class)
            ->set('betaEndsAt', 'no-es-una-fecha')
            ->call('toggleBeta', $this->winery->id);

        $this->assertFalse($this->winery->fresh()->is_beta_user);
    }

    public function test_bulk_deactivate_is_audited_with_affected_users(): void
    {
        Livewire::actingAs($this->admin)
            ->test(AdminUsersIndex::class)
            ->set('selectedUsers', [$this->winery->id, $this->viticulturist->id, $this->admin->id])
            ->call('bulkDeactivate');

        $this->assertFalse($this->winery->fresh()->can_login);
        $this->assertTrue($this->admin->fresh()->can_login);

        $event = SecurityEvent::where('event', 'users_bulk_deactivated')->first();
        $this->assertNotNull($event);
        $this->assertSame($this->admin->id, $event->admin_id);
        $this->assertEqualsCanonicalizing(
            [$this->winery->id, $this->viticulturist->id],
            $event->context['user_ids']
        );
    }

    public function test_bulk_activate_and_beta_operations_are_audited(): void
    {
        $this->winery->update(['can_login' => false]);

        Livewire::actingAs($this->admin)
            ->test(AdminUsersIndex::class)
            ->set('selectedUsers', [$this->winery->id])
            ->call('bulkActivate')
            ->set('betaEndsAt', now()->addMonth()->toDateString())
            ->set('selectedUsers', [$this->winery->id])
            ->call('bulkEnableBeta')
            ->set('selectedUsers', [$this->winery->id])
            ->call('bulkDisableBeta');

        foreach (['users_bulk_activated', 'users_bulk_beta_enabled', 'users_bulk_beta_disabled'] as $event) {
            $this->assertSame(1, SecurityEvent::where('event', $event)->count(), $event);
        }
    }

    public function test_bulk_operations_log_nothing_when_no_user_is_affected(): void
    {
        Livewire::actingAs($this->admin)
            ->test(AdminUsersIndex::class)
            ->set('selectedUsers', [$this->admin->id])
            ->call('bulkDeactivate');

        $this->assertSame(0, SecurityEvent::where('event', 'users_bulk_deactivated')->count());
    }
}
