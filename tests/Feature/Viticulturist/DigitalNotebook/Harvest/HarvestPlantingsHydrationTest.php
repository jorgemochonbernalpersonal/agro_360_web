<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Models\AutonomousCommunity;
use App\Models\GrapeVariety;
use App\Models\Municipality;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\Province;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

class HarvestPlantingsHydrationTest extends ViticulturistTestCase
{
    public function test_plantings_keep_their_variety_after_livewire_rehydration_with_one_query(): void
    {
        $viticulturist = $this->makeViticulturist();
        $plot = $this->makePlot($viticulturist);
        $varieties = collect(['TA', 'TB', 'TC'])->map(fn ($code) => GrapeVariety::firstOrCreate(
            ['code' => $code],
            ['name' => "Variedad {$code}", 'color' => 'red']
        ));
        $varieties->each(fn ($variety) => PlotPlanting::create([
            'plot_id' => $plot->id,
            'grape_variety_id' => $variety->id,
            'area_planted' => 1.5,
            'status' => 'active',
        ]));

        $this->actingAs($viticulturist);

        $component = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $plot->id);

        DB::enableQueryLog();
        $component->set('notes', 'segunda petición')->assertOk();
        $varietyQueries = collect(DB::getQueryLog())
            ->filter(fn ($query) => str_contains($query['query'], 'from `grape_varieties`'));
        DB::disableQueryLog();

        $component->assertSee('Variedad TA')->assertSee('Variedad TB')->assertSee('Variedad TC');
        $this->assertCount(1, $varietyQueries, 'La variedad debe cargarse en una sola consulta, no una por plantación.');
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
