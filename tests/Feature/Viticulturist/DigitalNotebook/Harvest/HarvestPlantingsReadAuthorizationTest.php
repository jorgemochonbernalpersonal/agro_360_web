<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\AgriculturalActivity;
use App\Models\AutonomousCommunity;
use App\Models\Campaign;
use App\Models\EstimatedYield;
use App\Models\GrapeReceptionBatch;
use App\Models\GrapeVariety;
use App\Models\Harvest;
use App\Models\Municipality;
use App\Models\PhytosanitaryProduct;
use App\Models\PhytosanitaryTreatment;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\Province;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ViticulturistTestCase;

/**
 * La lectura de plantaciones y variedades en los formularios de cosecha debe respetar la
 * titularidad de la parcela con la misma regla que se aplica al guardar (plots.viticulturist_id).
 */
class HarvestPlantingsReadAuthorizationTest extends ViticulturistTestCase
{
    private const FOREIGN = 'AJENA-9F3K';

    private const OWN = 'PROPIA-7Q2M';

    private static int $codeSeq = 0;

    private User $owner;

    private User $other;

    private Plot $ownPlot;

    private Plot $foreignPlot;

    private PlotPlanting $foreignPlanting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->makeViticulturist();
        $this->other = $this->makeViticulturist();
        $this->ownPlot = $this->plotWithPlantings($this->owner, self::OWN, 2);
        $this->foreignPlot = $this->plotWithPlantings($this->other, self::FOREIGN, 2);
        $this->foreignPlanting = $this->foreignPlot->plantings()->firstOrFail();
        $this->actingAs($this->owner);
    }

    // ── Creación ───────────────────────────────────────────────────────────────

    public function test_owner_sees_own_plantings_and_varieties(): void
    {
        $component = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $this->ownPlot->id);

        $this->assertCount(2, $component->get('availablePlantings'));
        $component->assertSee(self::OWN.'-0')->assertSee(self::OWN.'-1');
    }

    public function test_foreign_plot_exposes_nothing_in_state_html_or_snapshot(): void
    {
        $component = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $this->foreignPlot->id);

        $this->assertNothingForeignExposed($component);
        $component->assertSet('plot_id', '')->assertSet('plot_planting_id', '')->assertHasErrors('plot_id');
    }

    public function test_foreign_and_nonexistent_plot_are_indistinguishable(): void
    {
        $foreign = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $this->foreignPlot->id);
        $missing = Livewire::test(CreateHarvest::class)->set('plot_id', '99999999');

        $this->assertSame($foreign->errors()->toArray(), $missing->errors()->toArray());
        $this->assertSame($foreign->get('plot_id'), $missing->get('plot_id'));
        $this->assertCount(0, $missing->get('availablePlantings'));
    }

    #[DataProvider('invalidPlotIds')]
    public function test_invalid_plot_ids_are_handled_safely(mixed $value): void
    {
        $component = Livewire::test(CreateHarvest::class)->set('plot_id', $value);

        $this->assertCount(0, $component->get('availablePlantings'));
        $this->assertNull($component->get('selectedPlanting'));
        $this->assertNothingForeignExposed($component);
    }

    public static function invalidPlotIds(): array
    {
        return [['abc'], ['0'], [''], [null], [['1', '2']]];
    }

    public function test_foreign_planting_id_with_own_plot_exposes_nothing(): void
    {
        $component = Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->ownPlot->id)
            ->set('plot_planting_id', $this->foreignPlanting->id);

        $component->assertSet('plot_planting_id', '');
        $this->assertNull($component->get('selectedPlanting'));
        $this->assertNull($component->get('harvestLimitInfo'));
        $this->assertNothingForeignExposed($component);
    }

    public function test_switching_from_own_to_foreign_plot_clears_previous_selection(): void
    {
        $own = $this->ownPlot->plantings()->firstOrFail();
        $component = Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->ownPlot->id)
            ->set('plot_planting_id', $own->id)
            ->set('plot_id', (string) $this->foreignPlot->id);

        $component->assertSet('plot_planting_id', '')->assertSet('plot_id', '');
        $this->assertNull($component->get('selectedPlanting'));
        $this->assertNothingForeignExposed($component);
        $component->assertDontSee(self::OWN);
    }

    public function test_switching_between_own_plots_only_lists_the_new_plot(): void
    {
        $second = $this->plotWithPlantings($this->owner, 'SEGUNDA-4D8N', 2);
        $own = $this->ownPlot->plantings()->firstOrFail();

        $component = Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->ownPlot->id)
            ->set('plot_planting_id', $own->id)
            ->set('plot_id', (string) $second->id);

        $component->assertSet('plot_planting_id', '')->assertSee('SEGUNDA-4D8N-0')->assertDontSee(self::OWN);
        $this->assertCount(2, $component->get('availablePlantings'));
    }

    public function test_plot_transferred_between_requests_stops_being_readable(): void
    {
        $component = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $this->ownPlot->id);
        $component->assertSee(self::OWN.'-0');

        $this->ownPlot->forceFill(['viticulturist_id' => $this->other->id])->saveQuietly();

        $component->set('notes', 'otra petición');

        $component->assertDontSee(self::OWN)->assertSet('plot_id', '');
        $this->assertCount(0, $component->get('availablePlantings'));
        $this->assertStringNotContainsString(self::OWN, $this->clientPayload($component, 'snapshot'));
    }

    public function test_planting_moved_to_a_foreign_plot_between_requests_is_not_rendered(): void
    {
        $component = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $this->ownPlot->id);
        $moved = $this->ownPlot->plantings()->firstOrFail();
        $moved->forceFill(['plot_id' => $this->foreignPlot->id])->saveQuietly();

        $component->set('notes', 'otra petición');

        $component->assertDontSee($moved->grapeVariety->name);
        $this->assertCount(1, $component->get('availablePlantings'));
    }

    public function test_authorization_does_not_add_queries_per_planting(): void
    {
        $few = $this->secondRequestQueries($this->plotWithPlantings($this->owner, 'POCAS-1A1A', 2));
        $many = $this->secondRequestQueries($this->plotWithPlantings($this->owner, 'MUCHAS-2B2B', 8));

        $this->assertSame($few['total'], $many['total'], 'El número de consultas no debe crecer con las plantaciones.');
        $this->assertSame(1, $many['varieties'], 'La variedad debe cargarse en una sola consulta.');
    }

    public function test_saving_with_a_foreign_plot_is_still_rejected_without_writes(): void
    {
        $before = [Harvest::count(), AgriculturalActivity::count()];

        Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->foreignPlot->id)
            ->set('plot_planting_id', $this->foreignPlanting->id)
            ->set('total_weight', 500)
            ->set('destination_type', 'self_consumption')
            ->call('save')
            ->assertHasErrors('plot_id');

        $this->assertSame($before, [Harvest::count(), AgriculturalActivity::count()]);
    }

    // ── Edición ────────────────────────────────────────────────────────────────

    public function test_edit_form_loads_own_plantings_and_changes_to_another_own_plot(): void
    {
        $second = $this->plotWithPlantings($this->owner, 'SEGUNDA-4D8N', 2);
        $component = Livewire::test(EditHarvest::class, ['harvest' => $this->harvestOn($this->ownPlot)->id]);

        $component->assertSee(self::OWN.'-0')->set('plot_id', (string) $second->id)->assertSee('SEGUNDA-4D8N-0');
    }

    public function test_edit_form_with_foreign_plot_exposes_nothing(): void
    {
        $component = Livewire::test(EditHarvest::class, ['harvest' => $this->harvestOn($this->ownPlot)->id])
            ->set('plot_id', (string) $this->foreignPlot->id);

        $this->assertNothingForeignExposed($component);
        $component->assertSet('plot_id', '')->assertSet('plot_planting_id', '');
    }

    public function test_edit_form_with_foreign_planting_exposes_nothing(): void
    {
        $component = Livewire::test(EditHarvest::class, ['harvest' => $this->harvestOn($this->ownPlot)->id])
            ->set('plot_planting_id', $this->foreignPlanting->id);

        $this->assertNothingForeignExposed($component);
        $this->assertNull($component->get('selectedPlanting'));
    }

    public function test_edit_form_plot_transferred_between_requests_stops_being_readable(): void
    {
        $component = Livewire::test(EditHarvest::class, ['harvest' => $this->harvestOn($this->ownPlot)->id]);
        $this->ownPlot->forceFill(['viticulturist_id' => $this->other->id])->saveQuietly();

        $component->set('notes', 'otra petición');

        $component->assertDontSee(self::OWN);
        $this->assertCount(0, $component->get('availablePlantings'));
    }

    // ── Valores derivados ──────────────────────────────────────────────────────

    public function test_own_planting_computes_yield_on_create_and_edit(): void
    {
        $this->componentWithSelection()
            ->assertSet('yield_per_hectare', 333.333)
            ->set('total_weight', 3000)
            ->assertSet('yield_per_hectare', 2000.0);

        Livewire::test(EditHarvest::class, ['harvest' => $this->harvestOn($this->ownPlot)->id])
            ->set('total_weight', 3000)
            ->assertSet('yield_per_hectare', 2000.0);
    }

    #[DataProvider('unauthorizedPlantings')]
    public function test_create_derives_nothing_from_an_unauthorized_planting(string $case): void
    {
        $component = $this->componentWithSelection()
            ->set('plot_planting_id', $this->unauthorizedPlantingId($case));

        $this->assertNoPlantingDerivedState($component);
    }

    #[DataProvider('unauthorizedPlantings')]
    public function test_edit_derives_nothing_from_an_unauthorized_planting(string $case): void
    {
        $this->seedDerivedData($this->ownPlot);
        $component = Livewire::test(EditHarvest::class, ['harvest' => $this->harvestOn($this->ownPlot)->id]);
        $this->assertDerivedStatePresent($component);

        $component->set('plot_planting_id', $this->unauthorizedPlantingId($case));

        $this->assertNoPlantingDerivedState($component);
    }

    public static function unauthorizedPlantings(): array
    {
        return ['foreign' => ['foreign'], 'nonexistent' => ['nonexistent'], 'own of another plot' => ['another plot']];
    }

    public function test_a_planting_without_a_selected_plot_derives_nothing(): void
    {
        $component = Livewire::test(CreateHarvest::class)
            ->set('total_weight', 500)
            ->set('plot_planting_id', $this->foreignPlanting->id);

        $this->assertNoPlantingDerivedState($component);
    }

    #[DataProvider('emptyPlotSelections')]
    public function test_deselecting_the_plot_clears_derived_values_and_warnings(mixed $value): void
    {
        $this->applyTreatment($this->ownPlot);
        $component = $this->componentWithSelection()->assertSet('hasActiveWithdrawal', true);

        $component->set('plot_id', $value);

        $this->assertNoPlantingDerivedState($component);
        $this->assertNoWithdrawalWarning($component);
    }

    public static function emptyPlotSelections(): array
    {
        return [[''], ['0'], [null]];
    }

    // ── Cambios de titularidad y asociación entre peticiones ───────────────────

    public function test_transfer_between_requests_clears_derived_values_and_warnings(): void
    {
        $this->applyTreatment($this->ownPlot);
        $component = $this->componentWithSelection()->assertSet('hasActiveWithdrawal', true);
        $this->ownPlot->forceFill(['viticulturist_id' => $this->other->id])->saveQuietly();

        $component->set('notes', 'otra petición');

        $this->assertNoPlantingDerivedState($component);
        $this->assertNoWithdrawalWarning($component);
    }

    #[DataProvider('plantingDestinations')]
    public function test_selected_planting_moved_between_requests_is_dropped(string $destination): void
    {
        $component = $this->componentWithSelection();
        $plot = $destination === 'foreign' ? $this->foreignPlot : $this->plotWithPlantings($this->owner, 'DESTINO-5E5E', 1);
        $moved = $this->ownPlot->plantings()->firstOrFail();
        $moved->forceFill(['plot_id' => $plot->id])->saveQuietly();

        $component->set('notes', 'otra petición');

        $this->assertNoPlantingDerivedState($component);
        $this->assertCount(1, $component->get('availablePlantings'));
        $component->assertDontSee($moved->grapeVariety->name);
    }

    public static function plantingDestinations(): array
    {
        return [['foreign'], ['another own plot']];
    }

    #[DataProvider('serverOwnedProperties')]
    public function test_client_cannot_update_server_owned_models_after_a_transfer(string $property): void
    {
        $component = $this->componentWithSelection();
        $this->ownPlot->forceFill(['viticulturist_id' => $this->other->id])->saveQuietly();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set($property, null);
    }

    public static function serverOwnedProperties(): array
    {
        return [['availablePlantings'], ['availablePlantings.0'], ['selectedPlanting'], ['estimatedYield']];
    }

    // ── Rendimiento persistido ─────────────────────────────────────────────────

    #[DataProvider('editingRoles')]
    public function test_edit_save_stores_the_yield_of_the_newly_selected_planting(string $role): void
    {
        $user = $role === 'producer' ? $this->makeProducer() : $this->owner;
        $this->actingAs($user);
        $old = $this->plotWithPlantings($user, 'VIEJA-1C1C', 1);
        $new = $this->plotWithPlantings($user, 'NUEVA-2D2D', 1, 3.0);
        $harvest = $this->harvestOn($old, $user);

        $this->moveAndSave($harvest, $new)->assertHasNoErrors();

        $this->assertStoredPlanting($harvest, $new, '1000.000');
    }

    public static function editingRoles(): array
    {
        return ['viticulturist' => ['viticulturist'], 'producer' => ['producer']];
    }

    public function test_edit_save_after_the_previous_plot_was_transferred_uses_only_the_new_planting(): void
    {
        $new = $this->plotWithPlantings($this->owner, 'NUEVA-2D2D', 1, 3.0);
        $harvest = $this->harvestOn($this->ownPlot);
        $this->ownPlot->forceFill(['viticulturist_id' => $this->other->id])->saveQuietly();
        $harvest->plotPlanting->forceFill(['area_planted' => 7])->saveQuietly();

        $this->moveAndSave($harvest, $new)->assertHasNoErrors();

        $this->assertStoredPlanting($harvest, $new, '1000.000');
    }

    public function test_edit_save_with_the_same_planting_stores_the_recalculated_yield(): void
    {
        $harvest = $this->harvestOn($this->ownPlot);

        Livewire::test(EditHarvest::class, ['harvest' => $harvest->id])
            ->set('total_weight', 3000)
            ->assertSet('yield_per_hectare', 2000.0)
            ->set($this->workData())
            ->call('update')
            ->assertHasNoErrors();

        $this->assertSame('2000.000', $harvest->fresh()->yield_per_hectare);
    }

    public function test_edit_save_of_a_transferred_plot_writes_nothing(): void
    {
        $harvest = $this->harvestOn($this->ownPlot);
        $component = Livewire::test(EditHarvest::class, ['harvest' => $harvest->id]);
        $this->ownPlot->forceFill(['viticulturist_id' => $this->other->id])->saveQuietly();
        $before = $harvest->fresh()->getAttributes();

        $component->set('total_weight', 9000)->set($this->workData())->call('update')->assertHasErrors('plot_id');

        $this->assertSame($before, $harvest->fresh()->getAttributes());
    }

    public function test_opening_the_edit_form_of_a_transferred_plot_exposes_nothing(): void
    {
        $harvest = $this->harvestOn($this->ownPlot);
        $this->ownPlot->forceFill(['viticulturist_id' => $this->other->id])->saveQuietly();

        $component = Livewire::test(EditHarvest::class, ['harvest' => $harvest->id]);

        $component->assertDontSee(self::OWN);
        $this->assertCount(0, $component->get('availablePlantings'));
        $this->assertNull($component->get('selectedPlanting'));
    }

    public function test_create_save_stores_the_displayed_yield(): void
    {
        $this->harvestOn($this->ownPlot)->delete();

        $this->createAndSave($this->ownPlot)->assertHasNoErrors();

        $this->assertSame('2000.000', Harvest::latest('id')->firstOrFail()->yield_per_hectare);
    }

    public function test_create_save_on_a_planting_without_area_stores_no_yield(): void
    {
        $this->harvestOn($this->ownPlot)->delete();
        $empty = $this->plotWithPlantings($this->owner, 'SINAREA-3E3E', 1, 0);

        $this->createAndSave($empty)->assertHasNoErrors();

        $this->assertStoredPlanting(Harvest::latest('id')->firstOrFail(), $empty, null);
    }

    public function test_edit_save_into_a_planting_without_area_stores_no_yield(): void
    {
        $empty = $this->plotWithPlantings($this->owner, 'SINAREA-3E3E', 1, 0);
        $harvest = $this->harvestOn($this->ownPlot);

        $this->moveAndSave($harvest, $empty)->assertHasNoErrors();

        $this->assertStoredPlanting($harvest, $empty, null);
    }

    // ── Contrato del modelo compartido ─────────────────────────────────────────

    public function test_model_follows_every_reassignment_even_with_the_relation_loaded(): void
    {
        $second = $this->plotWithPlantings($this->owner, 'NUEVA-2D2D', 1, 3.0)->plantings()->firstOrFail();
        $third = $this->plotWithPlantings($this->owner, 'TERCERA-4F4F', 1, 5.0)->plantings()->firstOrFail();
        $harvest = Harvest::with('plotPlanting')->findOrFail($this->harvestOn($this->ownPlot)->id);

        foreach ([[$second, '833.333'], [$third, '500.000']] as [$planting, $expected]) {
            $harvest->update(['plot_planting_id' => $planting->id]);

            $this->assertSame($planting->id, $harvest->plotPlanting->id);
            $this->assertSame($expected, $harvest->fresh()->yield_per_hectare);
        }
    }

    public function test_model_reassigns_a_harvest_loaded_as_part_of_a_collection(): void
    {
        $this->harvestOn($this->ownPlot);
        $this->harvestOn($this->ownPlot);
        $second = $this->plotWithPlantings($this->owner, 'NUEVA-2D2D', 1, 3.0)->plantings()->firstOrFail();
        $harvest = Harvest::with('plotPlanting')->get()->first();

        $harvest->update(['plot_planting_id' => $second->id]);

        $this->assertSame('833.333', $harvest->fresh()->yield_per_hectare);
    }

    public function test_model_clears_the_yield_when_reassigned_to_a_planting_without_area(): void
    {
        $empty = $this->plotWithPlantings($this->owner, 'SINAREA-3E3E', 1, 0)->plantings()->firstOrFail();
        $harvest = Harvest::with('plotPlanting')->findOrFail($this->harvestOn($this->ownPlot)->id);

        $harvest->update(['plot_planting_id' => $empty->id]);

        $this->assertNull($harvest->fresh()->yield_per_hectare);
    }

    public function test_model_drops_an_outdated_yield_when_reweighing_without_area(): void
    {
        $harvest = $this->harvestOn($this->ownPlot);
        $this->ownPlot->plantings()->firstOrFail()->forceFill(['area_planted' => 0])->saveQuietly();
        $untouched = Harvest::findOrFail($harvest->id);

        $untouched->update(['notes' => 'sin repesar']);
        $this->assertSame('1666.667', $harvest->fresh()->yield_per_hectare);

        $untouched->update(['total_weight' => 3000]);
        $this->assertNull($harvest->fresh()->yield_per_hectare);
    }

    public function test_model_reuses_a_current_relation_without_reading_it_again(): void
    {
        $harvest = Harvest::with('plotPlanting')->findOrFail($this->harvestOn($this->ownPlot)->id);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $harvest->update(['total_weight' => 3000]);
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(0, $queries->filter(fn ($q) => str_contains($q['query'], 'from `plot_plantings`')));
        $this->assertSame('2000.000', $harvest->fresh()->yield_per_hectare);
    }

    // ── Apoyo ──────────────────────────────────────────────────────────────────

    private function makeProducer(): User
    {
        return User::factory()->create(['role' => 'producer', 'email_verified_at' => now(), 'can_login' => true]);
    }

    private function moveAndSave(Harvest $harvest, Plot $destination): Testable
    {
        return Livewire::test(EditHarvest::class, ['harvest' => $harvest->id])
            ->set('plot_id', (string) $destination->id)
            ->set('plot_planting_id', $destination->plantings()->firstOrFail()->id)
            ->set('total_weight', 3000)
            ->set($this->workData())
            ->call('update');
    }

    private function createAndSave(Plot $plot): Testable
    {
        return Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $plot->id)
            ->set('total_weight', 3000)
            ->set('plot_planting_id', $plot->plantings()->firstOrFail()->id)
            ->set('destination_type', 'self_consumption')
            ->set($this->workData())
            ->call('save');
    }

    /** @return array{workType: string, crew_member_id: int} */
    private function workData(): array
    {
        return ['workType' => 'individual', 'crew_member_id' => auth()->id()];
    }

    private function assertStoredPlanting(Harvest $harvest, Plot $plot, ?string $yield): void
    {
        $stored = $harvest->fresh();

        $this->assertSame($plot->plantings()->firstOrFail()->id, $stored->plot_planting_id);
        $this->assertSame($plot->id, $stored->activity->plot_id);
        $this->assertSame($yield, $stored->yield_per_hectare);
    }

    private function assertNothingForeignExposed(Testable $component): void
    {
        $component->assertDontSee(self::FOREIGN);
        $this->assertStringNotContainsString(self::FOREIGN, $this->clientPayload($component, 'snapshot'));
        $this->assertStringNotContainsString(self::FOREIGN, $this->clientPayload($component, 'effects'));
        $this->assertCount(0, collect($component->get('availablePlantings'))->filter(
            fn ($planting) => $planting->plot_id === $this->foreignPlot->id
        ));
        $this->assertNotSame($this->foreignPlanting->id, $component->get('selectedPlanting')?->id);
        $this->assertNotSame($this->foreignPlot->id, (int) $component->get('plot_id'));
        $this->assertNotSame($this->foreignPlanting->id, (int) $component->get('plot_planting_id'));
    }

    /** Lo que viaja al navegador: snapshot del estado público y efectos de la respuesta (HTML incluido). */
    private function clientPayload(Testable $component, string $part): string
    {
        return json_encode($component->__get($part), JSON_THROW_ON_ERROR);
    }

    private function componentWithSelection(): Testable
    {
        $this->seedDerivedData($this->ownPlot);

        $component = Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->ownPlot->id)
            ->set('total_weight', 500)
            ->set('plot_planting_id', $this->ownPlot->plantings()->firstOrFail()->id);
        $this->assertDerivedStatePresent($component);

        return $component;
    }

    /** Límite, estimación, cosecha previa y recepción: sin ellos los derivados nacen vacíos. */
    private function seedDerivedData(Plot $plot): void
    {
        $planting = $plot->plantings()->firstOrFail();
        $planting->update(['harvest_limit_kg' => 10000]);
        $campaignId = $this->harvestOn($plot)->activity->campaign_id;

        EstimatedYield::create([
            'plot_planting_id' => $planting->id,
            'campaign_id' => $campaignId,
            'estimated_by' => $this->owner->id,
            'estimated_yield_per_hectare' => 3000,
            'estimated_total_yield' => 4500,
            'estimation_date' => now()->toDateString(),
        ]);
        GrapeReceptionBatch::create([
            'winery_id' => $this->makeViticulturist()->id,
            'viticulturist_id' => $this->owner->id,
            'plot_planting_id' => $planting->id,
            'campaign_id' => $campaignId,
            'vintage_year' => now()->year,
            'total_weight_kg' => 800,
            'status' => 'open',
        ]);
    }

    private function assertDerivedStatePresent(Testable $component): void
    {
        $this->assertNotSame('', $component->get('plot_planting_id'));
        $this->assertNotEmpty($component->get('yield_per_hectare'));
        $this->assertNotNull($component->get('selectedPlanting'));
        $this->assertNotNull($component->get('estimatedYield'));
        $this->assertNotNull($component->get('harvestLimitInfo'));
        $this->assertNotNull($component->get('yieldVarianceInfo'));
        $this->assertGreaterThan(0, $component->get('totalHarvestedInCampaign'));
        $this->assertGreaterThan(0, $component->get('wineryReceivedKg'));
    }

    private function unauthorizedPlantingId(string $case): int
    {
        return match ($case) {
            'foreign' => $this->foreignPlanting->id,
            'nonexistent' => 99999999,
            'another plot' => $this->plotWithPlantings($this->owner, 'OTRA-6F6F', 1)->plantings()->firstOrFail()->id,
        };
    }

    private function assertNoPlantingDerivedState(Testable $component): void
    {
        $this->assertSame('', $component->get('plot_planting_id'));
        $this->assertSame('', $component->get('yield_per_hectare'));
        $this->assertNull($component->get('selectedPlanting'));
        $this->assertNull($component->get('estimatedYield'));
        $this->assertNull($component->get('harvestLimitInfo'));
        $this->assertNull($component->get('yieldVarianceInfo'));
        $this->assertSame(0.0, (float) $component->get('totalHarvestedInCampaign'));
        $this->assertSame(0.0, (float) $component->get('wineryReceivedKg'));
    }

    private function assertNoWithdrawalWarning(Testable $component): void
    {
        $this->assertFalse($component->get('hasActiveWithdrawal'));
        $this->assertSame([], $component->get('activeWithdrawalTreatments'));
    }

    private function applyTreatment(Plot $plot): void
    {
        $product = PhytosanitaryProduct::create([
            'user_id' => $this->owner->id, 'name' => 'Producto con plazo', 'registration_number' => 'ES-33333333',
            'withdrawal_period_days' => 30, 'registration_status' => 'active', 'active' => true,
        ]);
        $activity = AgriculturalActivity::create([
            'viticulturist_id' => $this->owner->id,
            'plot_id' => $plot->id,
            'campaign_id' => Campaign::where('viticulturist_id', $this->owner->id)->firstOrFail()->id,
            'activity_type' => 'phytosanitary',
            'activity_date' => now()->toDateString(),
            'phenological_stage' => 'brotacion',
        ]);
        PhytosanitaryTreatment::create(['activity_id' => $activity->id, 'product_id' => $product->id, 'area_treated' => 1]);
    }

    /** @return array{total: int, varieties: int} */
    private function secondRequestQueries(Plot $plot): array
    {
        $component = Livewire::test(CreateHarvest::class)->set('plot_id', (string) $plot->id);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $component->set('notes', 'segunda petición');
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();

        return [
            'total' => $queries->count(),
            'varieties' => $queries->filter(fn ($q) => str_contains($q['query'], 'from `grape_varieties`'))->count(),
        ];
    }

    private function plotWithPlantings(User $owner, string $label, int $count, float $area = 1.5): Plot
    {
        $ac = AutonomousCommunity::firstOrCreate(['code' => 'TST'], ['name' => 'Test AC']);
        $prov = Province::firstOrCreate(['code' => '00'], ['name' => 'Test Province', 'autonomous_community_id' => $ac->id]);
        $muni = Municipality::firstOrCreate(['code' => '00000'], ['name' => 'Test Municipality', 'province_id' => $prov->id]);

        $plot = Plot::factory()->create([
            'viticulturist_id' => $owner->id,
            'autonomous_community_id' => $ac->id,
            'province_id' => $prov->id,
            'municipality_id' => $muni->id,
            'active' => true,
        ]);

        foreach (range(0, $count - 1) as $i) {
            $variety = GrapeVariety::create(['code' => 'T'.++self::$codeSeq, 'name' => "{$label}-{$i}", 'color' => 'red']);
            PlotPlanting::create(['plot_id' => $plot->id, 'grape_variety_id' => $variety->id, 'area_planted' => $area, 'status' => 'active']);
        }

        return $plot;
    }

    private function harvestOn(Plot $plot, ?User $owner = null): Harvest
    {
        $owner ??= $this->owner;
        $campaign = Campaign::where('viticulturist_id', $owner->id)->first()
            ?? Campaign::getOrCreateActiveForYear($owner->id, now()->year);
        $campaign->update(['year' => now()->year, 'active' => true]);

        $activity = AgriculturalActivity::create([
            'viticulturist_id' => $owner->id,
            'plot_id' => $plot->id,
            'campaign_id' => $campaign->id,
            'activity_type' => 'harvest',
            'activity_date' => now()->format('Y-m-d'),
            'is_locked' => false,
        ]);

        return Harvest::create([
            'activity_id' => $activity->id,
            'plot_planting_id' => $plot->plantings()->firstOrFail()->id,
            'harvest_start_date' => now()->format('Y-m-d'),
            'total_weight' => 2500.0,
            'destination_type' => 'winery',
            'status' => 'active',
        ]);
    }
}
