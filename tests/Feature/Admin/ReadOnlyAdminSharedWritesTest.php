<?php

namespace Tests\Feature\Admin;

use App\Livewire\Plots\Create as PlotCreate;
use App\Livewire\Plots\Edit as PlotEdit;
use App\Livewire\Plots\Index as PlotIndex;
use App\Models\Client;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Fase S-B / G-3: el admin de solo lectura solo estaba bloqueado en los
 * componentes `Admin/*` (trait `WithReadOnlyGuard`). Parcelas, clientes y SIGPAC
 * son componentes compartidos cuyas Policies devolvían `true` para cualquier admin,
 * así que podía escribir en ellos. La restricción se aplica en las Policies, que
 * es lo que consultan esos componentes y las rutas `can:`.
 */
class ReadOnlyAdminSharedWritesTest extends TestCase
{
    use RefreshDatabase;

    // ── Policies: lectura permitida, escritura denegada ──────────────────────

    public function test_read_only_admin_can_view_but_not_write_plots(): void
    {
        $admin = $this->admin(readOnly: true);
        $plot = Plot::factory()->create();

        $this->assertTrue($admin->can('view', $plot));
        $this->assertFalse($admin->can('create', Plot::class));
        $this->assertFalse($admin->can('update', $plot));
        $this->assertFalse($admin->can('delete', $plot));
    }

    public function test_read_only_admin_can_view_but_not_write_clients(): void
    {
        $admin = $this->admin(readOnly: true);
        $client = Client::factory()->create();

        $this->assertTrue($admin->can('view', $client));
        $this->assertFalse($admin->can('create', Client::class));
        $this->assertFalse($admin->can('update', $client));
        $this->assertFalse($admin->can('delete', $client));
    }

    public function test_read_only_admin_cannot_write_plantings(): void
    {
        $admin = $this->admin(readOnly: true);
        $planting = PlotPlanting::factory()->create();

        $this->assertFalse($admin->can('create', PlotPlanting::class));
        $this->assertFalse($admin->can('create', [PlotPlanting::class, $planting->plot]));
        $this->assertFalse($admin->can('update', $planting));
        $this->assertFalse($admin->can('delete', $planting));
    }

    public function test_regular_admin_keeps_full_access(): void
    {
        $admin = $this->admin(readOnly: false);
        $plot = Plot::factory()->create();
        $client = Client::factory()->create();
        $planting = PlotPlanting::factory()->create();

        $this->assertTrue($admin->can('create', Plot::class));
        $this->assertTrue($admin->can('update', $plot));
        $this->assertTrue($admin->can('delete', $plot));
        $this->assertTrue($admin->can('create', Client::class));
        $this->assertTrue($admin->can('update', $client));
        $this->assertTrue($admin->can('create', PlotPlanting::class));
        $this->assertTrue($admin->can('update', $planting));
    }

    // ── Componentes y rutas que consumen esas Policies ───────────────────────

    public function test_read_only_admin_cannot_open_plot_create_or_edit(): void
    {
        $this->actingAs($this->admin(readOnly: true));
        $plot = Plot::factory()->create();

        Livewire::test(PlotCreate::class)->assertForbidden();
        Livewire::test(PlotEdit::class, ['plot' => $plot])->assertForbidden();
    }

    public function test_read_only_admin_cannot_toggle_plot_status(): void
    {
        $this->actingAs($this->admin(readOnly: true));
        $plot = Plot::factory()->create(['active' => true]);

        Livewire::test(PlotIndex::class)->call('toggleActive', $plot->id)->assertForbidden();

        $this->assertTrue($plot->fresh()->active);
    }

    public function test_read_only_admin_is_blocked_by_the_client_create_route(): void
    {
        $this->actingAs($this->admin(readOnly: true))
            ->get(route('clients.create'))
            ->assertForbidden();
    }

    public function test_regular_admin_can_open_the_client_create_route(): void
    {
        $this->actingAs($this->admin(readOnly: false))
            ->get(route('clients.create'))
            ->assertOk();
    }

    private function admin(bool $readOnly): User
    {
        return User::factory()->create([
            'role' => 'admin',
            'is_readonly_admin' => $readOnly,
            'email_verified_at' => now(),
        ]);
    }
}
