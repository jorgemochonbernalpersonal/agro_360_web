<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\AgriculturalActivity;
use App\Models\Harvest;
use App\Models\PhytosanitaryTreatment;
use App\Models\Plot;
use App\Models\PlotPlanting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

class HarvestPlantingPlotMatchTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private const TODAY = '2026-05-20';

    private const REASON = 'Motivo suficientemente largo para la prueba';

    private bool $preventedLazyLoading;

    private Plot $otherPlot;

    private Plot $foreignPlot;

    private PlotPlanting $ownPlanting;

    private PlotPlanting $otherPlanting;

    private PlotPlanting $foreignPlanting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 20)->setTime(10, 0));
        $this->preventedLazyLoading = Model::preventsLazyLoading();
        Model::preventLazyLoading(false);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading($this->preventedLazyLoading);

        parent::tearDown();
    }

    #[DataProvider('roles')]
    public function test_a_planting_of_the_selected_plot_is_saved(string $role): void
    {
        $this->world($role);

        $this->createForm($this->plot, $this->ownPlanting)->call('save')->assertHasNoErrors();

        $harvest = Harvest::sole();
        $this->assertSame($this->ownPlanting->id, $harvest->plot_planting_id);
        $this->assertSame($this->plot->id, $harvest->activity->plot_id);
    }

    #[DataProvider('roles')]
    public function test_a_planting_of_another_own_plot_is_rejected(string $role): void
    {
        $this->world($role);

        $this->createForm($this->plot, $this->otherPlanting)->call('save')->assertHasErrors(['plot_planting_id']);

        $this->assertNothingPersisted();
    }

    public function test_a_foreign_planting_is_rejected(): void
    {
        $this->world();

        $this->createForm($this->plot, $this->foreignPlanting)->call('save')->assertHasErrors(['plot_planting_id']);

        $this->assertNothingPersisted();
    }

    public function test_a_foreign_plot_with_an_own_planting_is_rejected(): void
    {
        $this->world();

        $this->createForm($this->foreignPlot, $this->ownPlanting)->call('save')->assertHasErrors(['plot_id']);

        $this->assertNothingPersisted();
    }

    public function test_a_missing_planting_is_rejected(): void
    {
        $this->world();

        $this->createForm($this->plot, $this->ownPlanting)
            ->set('plot_planting_id', 999999)
            ->call('save')
            ->assertHasErrors(['plot_planting_id']);

        $this->assertNothingPersisted();
    }

    public function test_changing_the_plot_drops_the_planting_chosen_for_the_previous_one(): void
    {
        $this->world();
        $second = $this->planting($this->otherPlot);

        $this->createForm($this->plot, $this->ownPlanting)
            ->set('plot_id', (string) $this->otherPlot->id)
            ->assertSet('plot_planting_id', '')
            ->call('save')
            ->assertHasErrors(['plot_planting_id']);

        $this->assertNotSame($second->id, $this->ownPlanting->id);
        $this->assertNothingPersisted();
    }

    public function test_changing_the_planting_to_one_of_another_plot_is_rejected(): void
    {
        $this->world();

        $this->createForm($this->plot, $this->ownPlanting)
            ->set('plot_planting_id', $this->otherPlanting->id)
            ->call('save')
            ->assertHasErrors(['plot_planting_id']);

        $this->assertNothingPersisted();
    }

    public function test_a_tampered_plot_after_choosing_the_planting_is_rejected_on_save(): void
    {
        $this->world();

        Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->otherPlot->id)
            ->set('plot_planting_id', $this->ownPlanting->id)
            ->set('activity_date', self::TODAY)
            ->set('harvest_start_date', self::TODAY)
            ->set('total_weight', 1000)
            ->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')
            ->set('crew_member_id', $this->owner->id)
            ->call('save')
            ->assertHasErrors(['plot_planting_id']);

        $this->assertNothingPersisted();
    }

    public function test_the_withdrawal_of_the_real_plot_cannot_be_dodged_with_a_mismatched_planting(): void
    {
        $this->world();
        $this->apply($this->plot, '2026-05-15', 10);

        $this->createForm($this->plot, $this->otherPlanting)
            ->assertSet('hasActiveWithdrawal', true)
            ->call('save')
            ->assertHasErrors(['plot_planting_id', 'withdrawalAcknowledged']);

        $this->assertNothingPersisted();
    }

    public function test_a_backdated_harvest_inside_the_period_keeps_its_warning_and_reason(): void
    {
        $this->world();
        $this->apply($this->plot, '2026-05-01', 10);

        $this->createForm($this->plot, $this->ownPlanting, '2026-05-05')
            ->assertSet('hasActiveWithdrawal', true)
            ->set('withdrawalAcknowledged', true)
            ->set('withdrawalReason', self::REASON)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertStringContainsString('Motivo: '.self::REASON, Harvest::sole()->activity->notes);
    }

    #[DataProvider('roles')]
    public function test_editing_keeps_a_matching_planting(string $role): void
    {
        $this->world($role);
        $harvest = $this->savedHarvest();

        $this->editForm($harvest)->call('update')->assertHasNoErrors();

        $this->assertSame($this->ownPlanting->id, $harvest->fresh()->plot_planting_id);
    }

    public function test_editing_rejects_a_planting_of_another_plot(): void
    {
        $this->world();
        $harvest = $this->savedHarvest();

        $this->editForm($harvest)
            ->set('plot_planting_id', $this->otherPlanting->id)
            ->call('update')
            ->assertHasErrors(['plot_planting_id']);

        $this->assertSame($this->ownPlanting->id, $harvest->fresh()->plot_planting_id);
    }

    public function test_editing_rejects_a_foreign_planting(): void
    {
        $this->world();
        $harvest = $this->savedHarvest();

        $this->editForm($harvest)
            ->set('plot_planting_id', $this->foreignPlanting->id)
            ->call('update')
            ->assertHasErrors(['plot_planting_id']);

        $this->assertSame($this->ownPlanting->id, $harvest->fresh()->plot_planting_id);
    }

    public function test_editing_a_plot_change_drops_the_stale_planting_and_persists_nothing(): void
    {
        $this->world();
        $harvest = $this->savedHarvest();

        $this->editForm($harvest)
            ->set('plot_id', (string) $this->otherPlot->id)
            ->assertSet('plot_planting_id', $this->otherPlanting->id)
            ->set('plot_planting_id', $this->ownPlanting->id)
            ->call('update')
            ->assertHasErrors(['plot_planting_id']);

        $this->assertSame($this->plot->id, $harvest->activity->fresh()->plot_id);
        $this->assertSame($this->ownPlanting->id, $harvest->fresh()->plot_planting_id);
    }

    public function test_editing_a_plot_change_to_a_plot_with_several_plantings_clears_the_selection(): void
    {
        $this->world();
        $this->planting($this->otherPlot);
        $harvest = $this->savedHarvest();

        $this->editForm($harvest)
            ->set('plot_id', (string) $this->otherPlot->id)
            ->assertSet('plot_planting_id', '')
            ->call('update')
            ->assertHasErrors(['plot_planting_id']);

        $this->assertSame($this->plot->id, $harvest->activity->fresh()->plot_id);
    }

    public function test_a_legacy_harvest_with_a_planting_of_another_plot_must_be_reselected_when_editing(): void
    {
        $this->world();
        $harvest = $this->savedHarvest();
        $harvest->forceFill(['plot_planting_id' => $this->otherPlanting->id])->save();

        $this->editForm($harvest)
            ->assertSet('plot_planting_id', $this->ownPlanting->id)
            ->call('update')
            ->assertHasNoErrors();

        $this->assertSame($this->ownPlanting->id, $harvest->fresh()->plot_planting_id);
    }

    public function test_editing_to_a_foreign_plot_is_rejected(): void
    {
        $this->world();
        $harvest = $this->savedHarvest();

        $this->editForm($harvest)
            ->set('plot_id', (string) $this->foreignPlot->id)
            ->set('plot_planting_id', $this->foreignPlanting->id)
            ->call('update')
            ->assertHasErrors(['plot_id']);

        $this->assertSame($this->plot->id, $harvest->activity->fresh()->plot_id);
    }

    public function test_editing_into_a_restriction_of_the_real_plot_still_requires_the_reason(): void
    {
        $this->world();
        $this->apply($this->plot, '2026-05-01', 10);
        $harvest = $this->savedHarvest();

        $this->editForm($harvest)
            ->set('activity_date', '2026-05-05')
            ->set('harvest_start_date', '2026-05-05')
            ->set('plot_planting_id', $this->otherPlanting->id)
            ->call('update')
            ->assertHasErrors(['plot_planting_id', 'withdrawalAcknowledged']);

        $this->assertSame(self::TODAY, $harvest->activity->fresh()->activity_date->toDateString());
    }

    public function test_a_locked_activity_cannot_be_edited(): void
    {
        $this->world();
        $harvest = $this->savedHarvest();
        $harvest->activity->forceFill(['is_locked' => true])->save();

        Livewire::test(EditHarvest::class, ['harvest' => $harvest->id])
            ->assertSet('plot_planting_id', '')
            ->assertSet('plot_id', '');
    }

    public function test_a_harvest_of_another_user_cannot_be_opened(): void
    {
        $this->world();
        $harvest = $this->savedHarvest();
        $this->actingAs($this->stranger);

        $this->expectException(ModelNotFoundException::class);

        Livewire::test(EditHarvest::class, ['harvest' => $harvest->id]);
    }

    public function test_a_plot_id_sent_as_an_array_is_a_validation_error(): void
    {
        $this->world();

        $this->createForm($this->plot, $this->ownPlanting)
            ->set('plot_id', [$this->plot->id])
            ->call('save')
            ->assertHasErrors(['plot_id']);

        $this->assertNothingPersisted();
    }

    public function test_a_planting_id_sent_as_an_array_is_a_validation_error(): void
    {
        $this->world();

        $this->createForm($this->plot, $this->ownPlanting)
            ->set('plot_planting_id', [$this->ownPlanting->id])
            ->call('save')
            ->assertHasErrors(['plot_planting_id']);

        $this->assertNothingPersisted();
    }

    public function test_array_identifiers_are_validation_errors_when_editing_and_change_nothing(): void
    {
        $this->world();
        $harvest = $this->savedHarvest();

        $this->editForm($harvest)->set('plot_id', [$this->otherPlot->id])->call('update')->assertHasErrors(['plot_id']);
        $this->editForm($harvest)->set('plot_planting_id', [$this->ownPlanting->id])->call('update')->assertHasErrors(['plot_planting_id']);

        $harvest->refresh();
        $this->assertSame($this->plot->id, $harvest->activity->plot_id);
        $this->assertSame($this->ownPlanting->id, $harvest->plot_planting_id);
    }

    public function test_non_numeric_identifiers_are_rejected(): void
    {
        $this->world();

        $this->createForm($this->plot, $this->ownPlanting)->set('plot_id', 'abc')->call('save')->assertHasErrors(['plot_id']);
        $this->createForm($this->plot, $this->ownPlanting)->set('plot_planting_id', 'abc')->call('save')->assertHasErrors(['plot_planting_id']);

        $this->assertNothingPersisted();
    }

    private function world(string $role = 'viticulturist'): void
    {
        $this->scenario($role);
        $this->ownPlanting = PlotPlanting::where('plot_id', $this->plot->id)->sole();
        $this->otherPlot = Plot::factory()->forViticulturist($this->owner)->create(['active' => true]);
        $this->otherPlanting = $this->planting($this->otherPlot);
        $this->foreignPlot = Plot::factory()->forViticulturist($this->stranger)->create(['active' => true]);
        $this->foreignPlanting = $this->planting($this->foreignPlot);
    }

    private function planting(Plot $plot): PlotPlanting
    {
        return PlotPlanting::create(['plot_id' => $plot->id, 'area_planted' => 1.0, 'status' => 'active']);
    }

    private function createForm(Plot $plot, PlotPlanting $planting, string $date = self::TODAY): Testable
    {
        return Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $plot->id)
            ->set('plot_planting_id', $planting->id)
            ->set('activity_date', $date)
            ->set('harvest_start_date', $date)
            ->set('total_weight', 1000)
            ->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')
            ->set('crew_member_id', $this->owner->id);
    }

    private function editForm(Harvest $harvest): Testable
    {
        return Livewire::test(EditHarvest::class, ['harvest' => $harvest->id])
            ->set('workType', 'individual')
            ->set('crew_member_id', $this->owner->id);
    }

    private function savedHarvest(): Harvest
    {
        $this->createForm($this->plot, $this->ownPlanting)->call('save')->assertHasNoErrors();

        return Harvest::with('activity')->sole();
    }

    private function apply(Plot $plot, string $date, int $days): void
    {
        $activity = AgriculturalActivity::create([
            'activity_type' => 'phytosanitary', 'viticulturist_id' => $this->owner->id, 'activity_date' => $date,
            'plot_id' => $plot->id, 'phenological_stage' => 'brotacion', 'campaign_id' => $this->campaign->id,
        ]);
        PhytosanitaryTreatment::create([
            'activity_id' => $activity->id,
            'product_id' => $this->product('own', ['withdrawal_period_days' => $days, 'registration_status' => 'active'])->id,
            'area_treated' => 1,
        ]);
    }

    private function assertNothingPersisted(): void
    {
        $this->assertSame(0, Harvest::count());
        $this->assertSame(0, AgriculturalActivity::where('activity_type', 'harvest')->count());
    }
}
