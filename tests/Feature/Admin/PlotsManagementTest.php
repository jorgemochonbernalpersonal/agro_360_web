<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Plots\Index;
use App\Models\Plot;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PlotsManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private Plot $plot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
        $this->owner = $this->user('viticulturist');
        $this->plot = Plot::factory()->create(['viticulturist_id' => $this->owner->id]);
    }

    public function test_reassigning_to_an_eligible_owner_persists_and_audits(): void
    {
        $winery = $this->user('winery');

        $this->reassign($this->admin, $winery->id);

        $this->assertSame($winery->id, $this->plot->fresh()->viticulturist_id);
        $event = SecurityEvent::where('event', 'plot_reassigned')->firstOrFail();
        $this->assertSame($this->owner->id, $event->context['from_user_id']);
        $this->assertSame($winery->id, $event->context['to_user_id']);
    }

    public function test_reassigning_to_an_admin_account_is_rejected(): void
    {
        $this->reassign($this->admin, $this->admin->id)->assertHasErrors('reassignViticulturistId');

        $this->assertSame($this->owner->id, $this->plot->fresh()->viticulturist_id);
        $this->assertSame(0, SecurityEvent::where('event', 'plot_reassigned')->count());
    }

    public function test_reassigning_to_a_nonexistent_user_is_rejected(): void
    {
        $this->reassign($this->admin, 99999999)->assertHasErrors('reassignViticulturistId');

        $this->assertSame($this->owner->id, $this->plot->fresh()->viticulturist_id);
    }

    public function test_reassigning_without_choosing_an_owner_is_rejected(): void
    {
        $this->reassign($this->admin, '')->assertHasErrors('reassignViticulturistId');

        $this->assertSame($this->owner->id, $this->plot->fresh()->viticulturist_id);
    }

    public function test_read_only_admin_cannot_reassign(): void
    {
        $readOnly = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => true]);

        $this->reassign($readOnly, $this->user('winery')->id);

        $this->assertSame($this->owner->id, $this->plot->fresh()->viticulturist_id);
        $this->assertSame(0, SecurityEvent::where('event', 'plot_reassigned')->count());
    }

    public function test_the_list_filters_by_search_and_only_admins_can_open_it(): void
    {
        $other = Plot::factory()->create(['viticulturist_id' => $this->owner->id, 'name' => 'Cuartel Singular']);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('search', 'singular')
            ->assertViewHas('plots', fn ($p) => $p->total() === 1 && $p->first()->id === $other->id);

        $this->actingAs($this->owner)->get(route('admin.plots.index'))->assertForbidden();
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'email_verified_at' => now(), 'can_login' => true, 'is_beta_user' => false]);
    }

    private function reassign(User $admin, int|string $to)
    {
        return Livewire::actingAs($admin)->test(Index::class)
            ->call('openReassignModal', $this->plot->id)
            ->set('reassignViticulturistId', $to)
            ->call('reassignViticulturist');
    }
}
