<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\AgriculturalActivity;
use App\Models\AutonomousCommunity;
use App\Models\Campaign;
use App\Models\GrapeVariety;
use App\Models\Harvest;
use App\Models\Municipality;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\Province;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ViticulturistTestCase;

/**
 * El rendimiento es un dato derivado: ningún valor llegado del cliente puede persistirse.
 */
class HarvestYieldIntegrityTest extends ViticulturistTestCase
{
    private const TAMPERED = 99999;

    private static int $codeSeq = 0;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->makeViticulturist();
        $this->actingAs($this->owner);
    }

    // ── Formularios ────────────────────────────────────────────────────────────

    public function test_form_create_without_area_stores_no_tampered_yield(): void
    {
        $this->createThroughForm($this->plot(area: 0), self::TAMPERED);

        $this->assertStoredYield(null, Harvest::latest('id')->firstOrFail());
    }

    public function test_form_create_with_area_stores_the_calculated_yield(): void
    {
        $this->createThroughForm($this->plot(area: 1.5), self::TAMPERED);

        $this->assertStoredYield('2000.000', Harvest::latest('id')->firstOrFail());
    }

    #[DataProvider('unusableClientValues')]
    public function test_form_raises_no_validation_error_for_the_yield(mixed $value): void
    {
        $this->createThroughForm($this->plot(area: 1.5), $value);

        $this->assertStoredYield('2000.000', Harvest::latest('id')->firstOrFail());
    }

    /** @return array<string, array{mixed}> */
    public static function unusableClientValues(): array
    {
        return ['text' => ['abc'], 'negative' => [-5]];
    }

    public function test_form_edit_without_area_keeps_the_stored_yield(): void
    {
        $plot = $this->plot(area: 1.5);
        $harvest = $this->harvestOn($plot);
        $this->removeArea($plot);

        $this->editThroughForm($harvest, ['yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield('1666.667', $harvest);
    }

    public function test_form_edit_without_area_keeps_an_empty_stored_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 0));

        $this->editThroughForm($harvest, ['yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield(null, $harvest);
    }

    public function test_form_edit_without_area_drops_the_yield_when_reweighing(): void
    {
        $plot = $this->plot(area: 1.5);
        $harvest = $this->harvestOn($plot);
        $this->removeArea($plot);

        $this->editThroughForm($harvest, ['total_weight' => 3000, 'yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield(null, $harvest);
    }

    public function test_form_edit_with_area_stores_the_calculated_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 1.5));

        $this->editThroughForm($harvest, ['yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield('1666.667', $harvest);
    }

    public function test_form_edit_moving_to_a_planting_without_area_drops_the_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 1.5));
        $destination = $this->plot(area: 0);

        $this->editThroughForm($harvest, [
            'plot_id' => (string) $destination->id,
            'plot_planting_id' => $destination->plantings()->firstOrFail()->id,
            'yield_per_hectare' => self::TAMPERED,
        ]);

        $this->assertSame($destination->plantings()->firstOrFail()->id, $harvest->fresh()->plot_planting_id);
        $this->assertStoredYield(null, $harvest);
    }

    public function test_form_edit_fills_an_empty_stored_yield_once_there_is_area(): void
    {
        $plot = $this->plot(area: 0);
        $harvest = $this->harvestOn($plot);
        $plot->plantings()->firstOrFail()->forceFill(['area_planted' => 1.5])->saveQuietly();

        $this->editThroughForm($harvest, ['yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield('1666.667', $harvest);
    }

    public function test_form_shows_the_same_yield_it_stores(): void
    {
        $plot = $this->plot(area: 1.5);

        $component = Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $plot->id)
            ->set('total_weight', 2500)
            ->set('plot_planting_id', $plot->plantings()->firstOrFail()->id)
            ->set('destination_type', 'self_consumption')
            ->set($this->workData())
            ->assertSet('yield_per_hectare', 1666.667);

        $component->call('save')->assertHasNoErrors();

        $this->assertStoredYield('1666.667', Harvest::latest('id')->firstOrFail());
    }

    // ── Modelo, sin formulario ─────────────────────────────────────────────────

    public function test_model_create_without_area_ignores_the_given_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 0), ['yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield(null, $harvest);
        $this->assertNull($harvest->yield_per_hectare);
    }

    public function test_model_create_with_area_replaces_the_given_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 1.5), ['yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield('1666.667', $harvest);
        $this->assertEquals(1666.667, $harvest->yield_per_hectare);
    }

    public function test_model_reassignment_to_a_planting_without_area_drops_the_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 1.5));
        $destination = $this->plot(area: 0)->plantings()->firstOrFail();

        Harvest::findOrFail($harvest->id)->update([
            'plot_planting_id' => $destination->id,
            'yield_per_hectare' => self::TAMPERED,
        ]);

        $this->assertStoredYield(null, $harvest);
    }

    public function test_model_create_without_planting_ignores_the_given_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 1.5), [
            'plot_planting_id' => null,
            'yield_per_hectare' => self::TAMPERED,
        ]);

        $this->assertStoredYield(null, $harvest);
    }

    public function test_model_update_without_area_keeps_the_stored_yield(): void
    {
        $plot = $this->plot(area: 1.5);
        $harvest = $this->harvestOn($plot);
        $this->removeArea($plot);
        $reloaded = Harvest::findOrFail($harvest->id);

        $reloaded->update(['yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield('1666.667', $harvest);
        $this->assertSame('1666.667', $reloaded->yield_per_hectare);
    }

    public function test_model_update_without_area_keeps_an_empty_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 0));

        Harvest::findOrFail($harvest->id)->update(['yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield(null, $harvest);
    }

    #[DataProvider('nonNumericValues')]
    public function test_model_update_without_area_tolerates_a_non_numeric_yield(string $value): void
    {
        $plot = $this->plot(area: 1.5);
        $harvest = $this->harvestOn($plot);
        $this->removeArea($plot);

        Harvest::findOrFail($harvest->id)->update(['yield_per_hectare' => $value, 'notes' => 'revisada']);

        $this->assertStoredYield('1666.667', $harvest);
        $this->assertSame('revisada', $harvest->fresh()->notes);

        Harvest::findOrFail($harvest->id)->update(['yield_per_hectare' => $value, 'total_weight' => 3000]);

        $this->assertStoredYield(null, $harvest);
    }

    /** @return array<string, array{string}> */
    public static function nonNumericValues(): array
    {
        return ['empty' => [''], 'text' => ['abc']];
    }

    public function test_model_partially_loaded_keeps_the_stored_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 1.5));
        $partial = Harvest::findOrFail($harvest->id, ['id', 'notes']);
        $partial->yield_per_hectare = self::TAMPERED;
        $partial->notes = 'parcial';

        $partial->save();

        $this->assertStoredYield('1666.667', $harvest);
        $this->assertSame('parcial', $harvest->fresh()->notes);
    }

    public function test_model_zero_weight_without_area_drops_the_yield(): void
    {
        $plot = $this->plot(area: 1.5);
        $harvest = $this->harvestOn($plot);
        $this->removeArea($plot);

        Harvest::findOrFail($harvest->id)->update(['total_weight' => 0, 'yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield(null, $harvest);
    }

    public function test_model_zero_weight_with_area_stores_the_calculated_zero(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 1.5));

        Harvest::findOrFail($harvest->id)->update(['total_weight' => 0, 'yield_per_hectare' => self::TAMPERED]);

        $this->assertStoredYield('0.000', $harvest);
    }

    public function test_model_partially_loaded_reassignment_drops_the_outdated_yield(): void
    {
        $harvest = $this->harvestOn($this->plot(area: 1.5));
        $destination = $this->plot(area: 0)->plantings()->firstOrFail();
        $partial = Harvest::findOrFail($harvest->id, ['id', 'plot_planting_id']);

        $partial->update(['plot_planting_id' => $destination->id]);

        $this->assertStoredYield(null, $harvest);
    }

    // ── Apoyo ──────────────────────────────────────────────────────────────────

    private function assertStoredYield(?string $expected, Harvest $harvest): void
    {
        $this->assertSame($expected, $harvest->fresh()->yield_per_hectare);
    }

    private function createThroughForm(Plot $plot, mixed $yield): void
    {
        $before = Harvest::count();

        Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $plot->id)
            ->set('total_weight', 3000)
            ->set('plot_planting_id', $plot->plantings()->firstOrFail()->id)
            ->set('destination_type', 'self_consumption')
            ->set($this->workData())
            ->set('yield_per_hectare', $yield)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($before + 1, Harvest::count());
    }

    /** @param array<string, mixed> $changes */
    private function editThroughForm(Harvest $harvest, array $changes): void
    {
        $component = Livewire::test(EditHarvest::class, ['harvest' => $harvest->id])
            ->set($this->workData());

        foreach ($changes as $property => $value) {
            $component->set($property, $value);
        }

        $component->call('update')->assertHasNoErrors();

        $this->assertNotNull($harvest->fresh()->edited_at, 'El formulario no llegó a guardar.');
    }

    /** @return array{workType: string, crew_member_id: int} */
    private function workData(): array
    {
        return ['workType' => 'individual', 'crew_member_id' => $this->owner->id];
    }

    private function removeArea(Plot $plot): void
    {
        $plot->plantings()->firstOrFail()->forceFill(['area_planted' => 0])->saveQuietly();
    }

    private function plot(float $area): Plot
    {
        $community = AutonomousCommunity::firstOrCreate(['code' => 'TST'], ['name' => 'Test AC']);
        $province = Province::firstOrCreate(['code' => '00'], ['name' => 'Test Province', 'autonomous_community_id' => $community->id]);
        $municipality = Municipality::firstOrCreate(['code' => '00000'], ['name' => 'Test Municipality', 'province_id' => $province->id]);
        $variety = GrapeVariety::create(['code' => 'Y'.++self::$codeSeq, 'name' => 'Variedad '.self::$codeSeq, 'color' => 'red']);

        $plot = Plot::factory()->create([
            'viticulturist_id' => $this->owner->id,
            'autonomous_community_id' => $community->id,
            'province_id' => $province->id,
            'municipality_id' => $municipality->id,
            'active' => true,
        ]);
        PlotPlanting::create(['plot_id' => $plot->id, 'grape_variety_id' => $variety->id, 'area_planted' => $area, 'status' => 'active']);

        return $plot;
    }

    /** @param array<string, mixed> $attributes */
    private function harvestOn(Plot $plot, array $attributes = []): Harvest
    {
        $campaign = Campaign::where('viticulturist_id', $this->owner->id)->first()
            ?? Campaign::getOrCreateActiveForYear($this->owner->id, now()->year);
        $campaign->update(['year' => now()->year, 'active' => true]);

        $activity = AgriculturalActivity::create([
            'viticulturist_id' => $this->owner->id,
            'plot_id' => $plot->id,
            'campaign_id' => $campaign->id,
            'activity_type' => 'harvest',
            'activity_date' => now()->format('Y-m-d'),
            'is_locked' => false,
        ]);

        return Harvest::create(array_merge([
            'activity_id' => $activity->id,
            'plot_planting_id' => $plot->plantings()->firstOrFail()->id,
            'harvest_start_date' => now()->format('Y-m-d'),
            'total_weight' => 2500.0,
            'destination_type' => 'winery',
            'status' => 'active',
        ], $attributes));
    }
}
