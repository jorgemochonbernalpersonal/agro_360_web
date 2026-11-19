<?php

namespace Tests\Feature\Viticulturist\RemoteSensing;

use App\Jobs\UpdatePlotSentinel2Job;
use App\Livewire\Viticulturist\RemoteSensing\ExecutiveDashboard;
use App\Models\AutonomousCommunity;
use App\Models\Municipality;
use App\Models\Plot;
use App\Models\PlotAlertPreference;
use App\Models\PlotRemoteSensing;
use App\Models\Province;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

/**
 * Fase 0 — S-2: `ExecutiveDashboard::$selectedPlotId` es una propiedad pública
 * (el cliente puede fijarla a cualquier id) y `loadSummary()`,
 * `generateData()` y `saveAlertSettings()` la usaban con `Plot::find()` sin
 * comprobar que la parcela pertenece al usuario autenticado.
 */
class ExecutiveDashboardOwnershipTest extends ViticulturistTestCase
{
    private const FOREIGN_MARKER = 'SATELITE-DE-LA-VICTIMA';

    private const OWN_MARKER = 'SATELITE-PROPIO';

    public function test_user_sees_summary_of_own_plot(): void
    {
        $owner = $this->makeViticulturist();
        $plot = $this->makePlot($owner);
        $this->makeRemoteSensing($plot, self::OWN_MARKER);

        $this->actingAs($owner);

        Livewire::test(ExecutiveDashboard::class)
            ->set('selectedPlotId', $plot->id)
            ->assertSet('selectedPlot.id', $plot->id)
            ->assertSet('summary.satellite', self::OWN_MARKER);
    }

    public function test_user_can_generate_data_for_own_plot(): void
    {
        Queue::fake();

        $owner = $this->makeViticulturist();
        $plot = $this->makePlot($owner);

        $this->actingAs($owner);

        Livewire::test(ExecutiveDashboard::class)
            ->set('selectedPlotId', $plot->id)
            ->call('generateData');

        Queue::assertPushed(UpdatePlotSentinel2Job::class);
    }

    public function test_user_can_save_alert_settings_for_own_plot(): void
    {
        $owner = $this->makeViticulturist();
        $plot = $this->makePlot($owner);

        $this->actingAs($owner);

        Livewire::test(ExecutiveDashboard::class)
            ->set('selectedPlotId', $plot->id)
            ->set('ndviThreshold', 0.45)
            ->call('saveAlertSettings')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('plot_alert_preferences', [
            'plot_id' => $plot->id,
            'user_id' => $owner->id,
        ]);
    }

    public function test_user_cannot_load_summary_of_another_users_plot(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();
        $foreignPlot = $this->makePlot($victim);
        $this->makeRemoteSensing($foreignPlot, self::FOREIGN_MARKER);

        $this->actingAs($attacker);

        $component = Livewire::test(ExecutiveDashboard::class)
            ->set('selectedPlotId', $foreignPlot->id);

        $component->assertSet('selectedPlot', null);

        $this->assertNotSame(self::FOREIGN_MARKER, $component->get('summary')['satellite'] ?? null);
        $this->assertSame([], $component->get('summary'));
    }

    public function test_user_cannot_read_a_summary_cached_by_the_owner(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();
        $foreignPlot = $this->makePlot($victim);
        $this->makeRemoteSensing($foreignPlot, self::FOREIGN_MARKER);

        // El dueño ya ha cargado su panel: el resumen queda en caché por plot_id.
        $this->actingAs($victim);
        Livewire::test(ExecutiveDashboard::class)->set('selectedPlotId', $foreignPlot->id);
        $this->assertTrue(Cache::has("executive_dashboard_summary_{$foreignPlot->id}"));

        $this->actingAs($attacker);
        $component = Livewire::test(ExecutiveDashboard::class)
            ->set('selectedPlotId', $foreignPlot->id);

        $this->assertSame([], $component->get('summary'));
    }

    public function test_user_cannot_enqueue_sentinel_job_for_another_users_plot(): void
    {
        Queue::fake();

        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();
        $foreignPlot = $this->makePlot($victim);

        $this->actingAs($attacker);

        Livewire::test(ExecutiveDashboard::class)
            ->set('selectedPlotId', $foreignPlot->id)
            ->call('generateData');

        Queue::assertNotPushed(UpdatePlotSentinel2Job::class);
    }

    public function test_user_cannot_save_alert_settings_for_another_users_plot(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();
        $foreignPlot = $this->makePlot($victim);

        $this->actingAs($attacker);

        Livewire::test(ExecutiveDashboard::class)
            ->set('selectedPlotId', $foreignPlot->id)
            ->set('ndviThreshold', 0.45)
            ->call('saveAlertSettings');

        $this->assertSame(0, PlotAlertPreference::where('plot_id', $foreignPlot->id)->count());
    }

    public function test_user_cannot_invalidate_cache_of_another_users_plot(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();
        $foreignPlot = $this->makePlot($victim);

        $key = "executive_dashboard_summary_{$foreignPlot->id}";
        Cache::put($key, ['sentinel' => true], 300);

        $this->actingAs($attacker);

        Livewire::test(ExecutiveDashboard::class)
            ->set('selectedPlotId', $foreignPlot->id)
            ->call('refreshData');

        $this->assertTrue(Cache::has($key));
    }

    private function makeRemoteSensing(Plot $plot, string $marker): PlotRemoteSensing
    {
        return PlotRemoteSensing::create([
            'plot_id' => $plot->id,
            'image_date' => now()->subDay()->toDateString(),
            'ndvi_mean' => 0.62,
            'image_source' => $marker,
        ]);
    }

    private function makePlot($viticulturist): Plot
    {
        $ac = AutonomousCommunity::firstOrCreate(['code' => 'TST'], ['name' => 'Test AC']);
        $prov = Province::firstOrCreate(['code' => '00'], ['name' => 'Test Province', 'autonomous_community_id' => $ac->id]);
        $muni = Municipality::firstOrCreate(['code' => '00000'], ['name' => 'Test Municipality', 'province_id' => $prov->id]);

        return Plot::factory()->create([
            'viticulturist_id' => $viticulturist->id,
            'autonomous_community_id' => $ac->id,
            'province_id' => $prov->id,
            'municipality_id' => $muni->id,
            'active' => true,
        ]);
    }
}
