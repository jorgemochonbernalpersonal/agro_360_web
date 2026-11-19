<?php

namespace Tests\Feature\Winery\Viticulturists;

use App\Livewire\Winery\Viticulturists\Invite;
use App\Models\NotebookAccessRequest;
use App\Models\Plot;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Feature\WineryTestCase;

/**
 * Caracterización del vínculo C1 (bodega → viticultor real) en Livewire, con el
 * interruptor `links.enabled.winery_viticulturist_own` APAGADO.
 *
 * Fija lo que el código hace HOY. No es una especificación deseada: varios
 * comportamientos (p. ej. que `update` arrastre columnas de la fila sin bodega)
 * se documentan tal cual están.
 */
class InviteLinkCharacterizationTest extends WineryTestCase
{
    private User $winery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->winery = $this->makeWinery();
        $this->actingAs($this->winery);
    }

    // ── cuenta real sin vínculo previo ────────────────────────────────────────

    public function test_link_creates_row_with_current_column_values(): void
    {
        $viticulturist = $this->realViticulturist();

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $this->assertDatabaseCount('winery_viticulturist', 1);
        $row = WineryViticulturist::firstOrFail();
        $this->assertSame($this->winery->id, $row->winery_id);
        $this->assertSame($viticulturist->id, $row->viticulturist_id);
        $this->assertSame(WineryViticulturist::SOURCE_OWN, $row->source);
        $this->assertSame($this->winery->id, $row->assigned_by);
        $this->assertFalse($row->notebook_access);
        $this->assertNull($row->notebook_granted_at);
        $this->assertNull($row->supervisor_id);
        $this->assertNull($row->parent_viticulturist_id);
        $this->assertNull($row->notes);
        $this->assertNull($row->link_request_id);
    }

    public function test_link_responds_with_success_toast_and_redirect_to_index(): void
    {
        $viticulturist = $this->realViticulturist(['name' => 'Rosa Vid']);

        Livewire::test(Invite::class)
            ->call('link', $viticulturist->id)
            ->assertDispatched('toast', type: 'success', message: 'Rosa Vid ha sido vinculado a tu bodega.')
            ->assertRedirect(route('winery.viticulturists.index'));
    }

    public function test_link_does_not_create_notebook_access_request(): void
    {
        $viticulturist = $this->realViticulturist();

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $this->assertSame(0, NotebookAccessRequest::count());
    }

    public function test_link_sends_no_notifications_and_uses_no_link_infrastructure(): void
    {
        Notification::fake();
        $viticulturist = $this->realViticulturist();

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        Notification::assertNothingSent();
        $this->assertNoLinkInfrastructureUsed();
    }

    public function test_link_forgets_the_has_viticulturists_cache_through_the_created_observer(): void
    {
        $key = "winery:{$this->winery->id}:has_viticulturists";
        Cache::put($key, false, 600);

        Livewire::test(Invite::class)->call('link', $this->realViticulturist()->id);

        $this->assertFalse(Cache::has($key));
    }

    // ── herencia de beta (solo Livewire) ──────────────────────────────────────

    public function test_link_inherits_beta_from_an_active_beta_winery(): void
    {
        $endsAt = now()->addDays(20)->endOfDay();
        $this->winery->update(['is_beta_user' => true, 'beta_ends_at' => $endsAt]);
        $viticulturist = $this->realViticulturist(['is_beta_user' => false]);

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $viticulturist->refresh();
        $this->assertTrue($viticulturist->is_beta_user);
        $this->assertTrue((bool) $viticulturist->beta_access_granted);
        $this->assertSame($endsAt->toDateString(), $viticulturist->beta_ends_at->toDateString());
    }

    public function test_link_does_not_overwrite_the_beta_of_a_viticulturist_that_already_has_it(): void
    {
        $this->winery->update(['is_beta_user' => true, 'beta_ends_at' => now()->addDays(20)->endOfDay()]);
        $ownEnd = now()->addDays(90)->endOfDay();
        $viticulturist = $this->realViticulturist(['is_beta_user' => true, 'beta_ends_at' => $ownEnd]);

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $this->assertSame($ownEnd->toDateString(), $viticulturist->fresh()->beta_ends_at->toDateString());
    }

    public function test_link_does_not_grant_beta_when_the_winery_is_not_on_beta(): void
    {
        $this->winery->update(['is_beta_user' => false, 'beta_ends_at' => null]);
        $viticulturist = $this->realViticulturist(['is_beta_user' => false]);

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $this->assertFalse((bool) $viticulturist->fresh()->is_beta_user);
    }

    // ── fila sin bodega (winery_id NULL) ──────────────────────────────────────

    public function test_link_updates_the_row_without_winery_and_keeps_its_other_columns(): void
    {
        $viticulturist = $this->realViticulturist();
        $parent = $this->realViticulturist();
        $existing = $this->rowWithoutWinery($viticulturist, $parent);

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $this->assertDatabaseCount('winery_viticulturist', 1);
        $row = $existing->fresh();
        $this->assertSame($this->winery->id, $row->winery_id);
        $this->assertSame(WineryViticulturist::SOURCE_OWN, $row->source);
        $this->assertSame($this->winery->id, $row->assigned_by);
        // Efecto actual de usar `update`: lo que ya traía la fila se conserva.
        $this->assertSame($parent->id, $row->parent_viticulturist_id);
        $this->assertTrue($row->notebook_access);
        $this->assertSame('Nota previa', $row->notes);
        $this->assertNull($row->link_request_id);
    }

    public function test_link_through_the_row_without_winery_does_not_fire_the_created_observer(): void
    {
        $viticulturist = $this->realViticulturist();
        $this->rowWithoutWinery($viticulturist, $this->realViticulturist());
        $key = "winery:{$this->winery->id}:has_viticulturists";
        Cache::put($key, false, 600);

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        // Peculiaridad actual: `update` no dispara `created`, la caché queda sin vaciar.
        $this->assertTrue(Cache::has($key));
    }

    public function test_link_through_the_row_without_winery_still_inherits_beta_and_skips_notebook_request(): void
    {
        $this->winery->update(['is_beta_user' => true, 'beta_ends_at' => now()->addDays(20)->endOfDay()]);
        $viticulturist = $this->realViticulturist(['is_beta_user' => false]);
        $this->rowWithoutWinery($viticulturist, $this->realViticulturist());

        Livewire::test(Invite::class)
            ->call('link', $viticulturist->id)
            ->assertRedirect(route('winery.viticulturists.index'));

        $this->assertTrue((bool) $viticulturist->fresh()->is_beta_user);
        $this->assertSame(0, NotebookAccessRequest::count());
    }

    // ── bloqueos previos a la escritura ───────────────────────────────────────

    public function test_link_when_already_linked_to_this_winery_only_shows_an_error(): void
    {
        $this->winery->update(['is_beta_user' => true, 'beta_ends_at' => now()->addDays(20)->endOfDay()]);
        $viticulturist = $this->realViticulturist(['is_beta_user' => false]);
        $row = $this->linkRow($this->winery, $viticulturist);
        $before = $row->fresh()->toArray();

        Livewire::test(Invite::class)
            ->set('confirmingId', $viticulturist->id)
            ->call('link', $viticulturist->id)
            ->assertDispatched('toast', type: 'error', message: 'Este viticultor ya está vinculado a tu bodega.')
            ->assertNoRedirect()
            ->assertSet('confirmingId', null);

        $this->assertDatabaseCount('winery_viticulturist', 1);
        $this->assertSame($before, $row->fresh()->toArray());
        $this->assertFalse((bool) $viticulturist->fresh()->is_beta_user);
    }

    public function test_link_is_blocked_when_the_viticulturist_belongs_to_another_winery(): void
    {
        $otherWinery = $this->makeOtherWinery();
        $viticulturist = $this->realViticulturist(['is_beta_user' => false]);
        $row = $this->linkRow($otherWinery, $viticulturist);
        $before = $row->fresh()->toArray();

        Livewire::test(Invite::class)
            ->set('confirmingId', $viticulturist->id)
            ->call('link', $viticulturist->id)
            ->assertDispatched('toast', type: 'error', message: 'Este viticultor ya está vinculado a otra bodega.')
            ->assertNoRedirect()
            ->assertSet('confirmingId', null);

        $this->assertDatabaseCount('winery_viticulturist', 1);
        $this->assertSame($before, $row->fresh()->toArray());
    }

    // ── cuentas fantasma y objetivos no válidos ───────────────────────────────

    public function test_link_with_an_unlinked_ghost_account_throws_model_not_found_and_writes_nothing(): void
    {
        $ghost = $this->ghostViticulturist();

        try {
            Livewire::test(Invite::class)->call('link', $ghost->id);
            $this->fail('Se esperaba ModelNotFoundException.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseCount('winery_viticulturist', 0);
        }
    }

    public function test_link_with_a_ghost_already_linked_shows_the_link_error_before_validating_the_target(): void
    {
        $otherWinery = $this->makeOtherWinery();
        $ownGhost = $this->ghostViticulturist();
        $foreignGhost = $this->ghostViticulturist();
        $this->linkRow($this->winery, $ownGhost);
        $this->linkRow($otherWinery, $foreignGhost);

        // El orden actual de las comprobaciones hace que estos casos no lleguen a findOrFail.
        Livewire::test(Invite::class)
            ->call('link', $ownGhost->id)
            ->assertDispatched('toast', type: 'error', message: 'Este viticultor ya está vinculado a tu bodega.')
            ->call('link', $foreignGhost->id)
            ->assertDispatched('toast', type: 'error', message: 'Este viticultor ya está vinculado a otra bodega.');

        $this->assertDatabaseCount('winery_viticulturist', 2);
    }

    public function test_link_rejects_targets_that_are_not_viticulturists_or_do_not_exist(): void
    {
        $targets = [
            $this->makeOtherWinery()->id,
            User::factory()->create(['role' => 'producer', 'can_login' => true])->id,
            User::factory()->create(['role' => 'supervisor', 'can_login' => true])->id,
            999999,
        ];

        foreach ($targets as $id) {
            try {
                Livewire::test(Invite::class)->call('link', $id);
                $this->fail("Se esperaba ModelNotFoundException para el id {$id}.");
            } catch (ModelNotFoundException) {
                $this->assertDatabaseCount('winery_viticulturist', 0);
            }
        }
    }

    // ── acceso a la pantalla y alcance de datos ───────────────────────────────

    public function test_viticulturist_role_cannot_open_the_invite_screen(): void
    {
        $this->actingAs($this->realViticulturist())
            ->get(route('winery.viticulturists.invite'))
            ->assertForbidden();
    }

    public function test_after_linking_the_winery_can_view_but_not_edit_the_plots_of_a_real_viticulturist(): void
    {
        $viticulturist = $this->realViticulturist();
        $plot = Plot::factory()->forViticulturist($viticulturist)->create();
        $this->assertFalse($this->winery->can('view', $plot));

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $this->assertTrue($this->winery->fresh()->can('view', $plot));
        $this->assertFalse($this->winery->fresh()->can('update', $plot));
    }

    private function realViticulturist(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['role' => 'viticulturist', 'can_login' => true], $attributes));
    }

    private function ghostViticulturist(): User
    {
        return User::factory()->create(['role' => 'viticulturist', 'can_login' => false]);
    }

    private function linkRow(User $winery, User $viticulturist): WineryViticulturist
    {
        return WineryViticulturist::create([
            'winery_id' => $winery->id,
            'viticulturist_id' => $viticulturist->id,
            'source' => WineryViticulturist::SOURCE_OWN,
            'assigned_by' => $winery->id,
        ]);
    }

    private function rowWithoutWinery(User $viticulturist, User $parent): WineryViticulturist
    {
        return WineryViticulturist::create([
            'winery_id' => null,
            'viticulturist_id' => $viticulturist->id,
            'source' => WineryViticulturist::SOURCE_VITICULTURIST,
            'assigned_by' => null,
            'parent_viticulturist_id' => $parent->id,
            'notebook_access' => true,
            'notes' => 'Nota previa',
        ]);
    }

    private function assertNoLinkInfrastructureUsed(): void
    {
        $this->assertSame(0, DB::table('link_requests')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'like', 'link_%')->count());
        $this->assertFalse(config('links.enabled.winery_viticulturist_own'));
    }
}
