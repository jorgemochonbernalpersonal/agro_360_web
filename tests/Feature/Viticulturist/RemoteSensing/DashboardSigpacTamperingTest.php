<?php

namespace Tests\Feature\Viticulturist\RemoteSensing;

use App\Livewire\Viticulturist\RemoteSensing\Dashboard;
use App\Models\MultipartPlotSigpac;
use App\Models\Plot;
use App\Models\SigpacCode;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

/**
 * SEG-1: `Dashboard::$allSigpacs` es un array público sin bloquear. El control
 * anti-IDOR de `updatedSelectedSigpacId()` comparaba el id elegido con ese mismo
 * array (manipulable por el cliente) y `deriveSelectedPlot()` resolvía la
 * parcela con `Plot::find()` sin alcance.
 */
class DashboardSigpacTamperingTest extends ViticulturistTestCase
{
    private const FOREIGN_PLOT_NAME = 'PARCELA-DE-LA-VICTIMA';

    private const FORGED_SIGPAC_ID = 999999;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Queue::fake();
    }

    // ── Comportamiento legítimo preservado ───────────────────────────────────

    public function test_owner_dashboard_selects_own_plot(): void
    {
        $owner = $this->makeViticulturist();
        $plot = Plot::factory()->forViticulturist($owner)->create(['name' => 'PARCELA-PROPIA']);
        $this->attachSigpacGeometry($plot);

        $this->actingAs($owner);

        Livewire::test(Dashboard::class)
            ->assertSet('selectedPlot.id', $plot->id)
            ->assertSee('PARCELA-PROPIA');
    }

    public function test_winery_peer_plot_remains_selectable_as_a_read_only_view(): void
    {
        $viewer = $this->makeViticulturist();
        $peer = $this->makePeerInSameWinery($viewer);
        $peerPlot = Plot::factory()->forViticulturist($peer)->create(['name' => 'PARCELA-DEL-PAR']);
        $sigpac = $this->attachSigpacGeometry($peerPlot);

        $this->actingAs($viewer);

        Livewire::test(Dashboard::class)
            ->set('selectedSigpacId', $sigpac->id)
            ->assertSet('selectedPlot.id', $peerPlot->id);
    }

    // ── Manipulación del cliente rechazada ───────────────────────────────────

    public function test_tampered_sigpac_list_never_selects_nor_renders_a_foreign_plot(): void
    {
        $attacker = $this->makeViticulturist();
        $foreign = Plot::factory()->forViticulturist($this->makeOtherViticulturist())
            ->create(['name' => self::FOREIGN_PLOT_NAME]);

        $this->actingAs($attacker);

        $component = Livewire::test(Dashboard::class);

        try {
            $component->set('allSigpacs', [$this->forgedSigpac($foreign)])
                ->set('selectedSigpacId', self::FORGED_SIGPAC_ID);
        } catch (CannotUpdateLockedPropertyException) {
        }

        $this->assertNull($component->get('selectedPlot'));
        $component->assertDontSee(self::FOREIGN_PLOT_NAME);
    }

    public function test_plot_that_left_the_read_scope_is_not_resolved_from_the_loaded_list(): void
    {
        $viewer = $this->makeViticulturist();
        $ownPlot = Plot::factory()->forViticulturist($viewer)->create(['name' => 'PARCELA-PROPIA']);
        $this->attachSigpacGeometry($ownPlot);
        $peer = $this->makePeerInSameWinery($viewer);
        $peerPlot = Plot::factory()->forViticulturist($peer)->create(['name' => 'PARCELA-DEL-PAR']);
        $sigpac = $this->attachSigpacGeometry($peerPlot);

        $this->actingAs($viewer);

        $component = Livewire::test(Dashboard::class)
            ->assertSet('selectedPlot.id', $ownPlot->id);

        WineryViticulturist::where('viticulturist_id', $peer->id)->delete();

        $component->set('selectedSigpacId', $sigpac->id);

        $this->assertNull($component->get('selectedPlot'));
    }

    public function test_selecting_a_sigpac_outside_the_server_list_is_forbidden(): void
    {
        $this->actingAs($this->makeViticulturist());

        Livewire::test(Dashboard::class)
            ->set('selectedSigpacId', self::FORGED_SIGPAC_ID)
            ->assertForbidden();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function forgedSigpac(Plot $plot): array
    {
        return [
            'id' => self::FORGED_SIGPAC_ID,
            'plot_id' => $plot->id,
            'plot_name' => 'Recinto',
            'sigpac_code' => '00:00:000:00:000:000:00',
            'display_name' => 'Recinto',
            'area_ha' => 0,
            'centroid' => null,
        ];
    }

    private function attachSigpacGeometry(Plot $plot): MultipartPlotSigpac
    {
        $polygon = 'POLYGON((-3.70 40.40, -3.69 40.40, -3.69 40.41, -3.70 40.41, -3.70 40.40))';

        $geometryId = DB::table('plot_geometry')->insertGetId([
            'coordinates' => DB::raw("ST_GeomFromText('{$polygon}', 4326)"),
            'centroid' => DB::raw("ST_Centroid(ST_GeomFromText('{$polygon}', 4326))"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return MultipartPlotSigpac::create([
            'plot_id' => $plot->id,
            'sigpac_code_id' => SigpacCode::create(['code' => '28:079:0:0:1:1:1'])->id,
            'plot_geometry_id' => $geometryId,
        ]);
    }

    private function makePeerInSameWinery(User $viticulturist): User
    {
        $wineryId = WineryViticulturist::where('viticulturist_id', $viticulturist->id)->value('winery_id');
        $peer = $this->makeOtherViticulturist();

        WineryViticulturist::create([
            'winery_id' => $wineryId,
            'viticulturist_id' => $peer->id,
            'source' => WineryViticulturist::SOURCE_OWN,
            'assigned_by' => $wineryId,
        ]);

        return $peer;
    }
}
