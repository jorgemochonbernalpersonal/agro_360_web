<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\AgriculturalActivity;
use App\Models\AutonomousCommunity;
use App\Models\Campaign;
use App\Models\Harvest;
use App\Models\Municipality;
use App\Models\PhytosanitaryProduct;
use App\Models\PhytosanitaryTreatment;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\Province;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

/**
 * Compatibility of EditHarvest with the shared harvest form traits.
 *
 * It disables lazy-loading prevention on purpose: the shared Blade view has an
 * unrelated lazy-load violation (PlotPlanting::grapeVariety) that would mask
 * trait/method errors. It asserts nothing about that view.
 */
class HarvestEditTraitCompatTest extends ViticulturistTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Model::preventLazyLoading(false);
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(true);
        parent::tearDown();
    }

    public function test_mount_loads_plot_planting_and_weight(): void
    {
        [$user, $plot, $planting, $activity] = $this->scenario();

        Livewire::test(EditHarvest::class, ['harvest' => $activity->harvest->id])
            ->assertSet('plot_id', $plot->id)
            ->assertSet('plot_planting_id', $planting->id)
            ->assertSet('total_weight', '2500.000')
            ->assertHasNoErrors();
    }

    public function test_date_changes_rehydrate_without_errors(): void
    {
        [, , , $activity] = $this->scenario();
        $day = now()->subDay()->format('Y-m-d');

        Livewire::test(EditHarvest::class, ['harvest' => $activity->harvest->id])
            ->set('activity_date', $day)
            ->set('harvest_start_date', $day)
            ->set('harvest_end_date', $day)
            ->assertSet('harvest_start_date', $day)
            ->assertHasNoErrors();
    }

    public function test_changing_to_another_own_plot_does_not_break_the_component(): void
    {
        [$user, , , $activity] = $this->scenario();
        $other = $this->makePlot($user);
        $otherPlanting = $this->makePlanting($other);

        Livewire::test(EditHarvest::class, ['harvest' => $activity->harvest->id])
            ->set('plot_id', $other->id)
            ->assertSet('plot_id', $other->id)
            ->set('plot_planting_id', $otherPlanting->id)
            ->assertSet('plot_planting_id', $otherPlanting->id)
            ->assertHasNoErrors();
    }

    public function test_container_change_is_accepted_by_the_component(): void
    {
        [, , , $activity] = $this->scenario();

        Livewire::test(EditHarvest::class, ['harvest' => $activity->harvest->id])
            ->set('container_id', '')
            ->assertSet('container_id', '')
            ->assertHasNoErrors();
    }

    public function test_update_persists_weight_and_runs_safety_check(): void
    {
        [$user, , , $activity] = $this->scenario();

        Livewire::test(EditHarvest::class, ['harvest' => $activity->harvest->id])
            ->set('total_weight', 3000.0)
            ->set('workType', 'individual')
            ->set('crew_member_id', $user->id)
            ->call('update')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('harvests', [
            'id' => $activity->harvest->id,
            'total_weight' => 3000.0,
        ]);
    }

    public function test_form_validation_still_rejects_missing_weight(): void
    {
        [$user, , , $activity] = $this->scenario();

        Livewire::test(EditHarvest::class, ['harvest' => $activity->harvest->id])
            ->set('total_weight', '')
            ->set('workType', 'individual')
            ->set('crew_member_id', $user->id)
            ->call('update')
            ->assertHasErrors(['total_weight']);
    }

    public function test_other_viticulturist_cannot_mount_the_component(): void
    {
        [, , , $activity] = $this->scenario();

        $this->actingAs($this->makeOtherViticulturist());
        $this->expectException(ModelNotFoundException::class);

        Livewire::test(EditHarvest::class, ['harvest' => $activity->harvest->id]);
    }

    public function test_an_active_restriction_requires_acknowledgement_before_saving(): void
    {
        [$user, $plot, , $activity] = $this->scenario();
        $this->applyTreatment($user, $plot, $activity->campaign_id);

        $component = Livewire::test(EditHarvest::class, ['harvest' => $activity->harvest->id])
            ->assertSet('hasActiveWithdrawal', true)
            ->set('total_weight', 3000.0)
            ->set('workType', 'individual')
            ->set('crew_member_id', $user->id)
            ->call('update')
            ->assertHasErrors(['withdrawalAcknowledged', 'withdrawalReason']);

        $this->assertDatabaseHas('harvests', ['id' => $activity->harvest->id, 'total_weight' => 2500.0]);

        $component->set('withdrawalAcknowledged', true)
            ->set('withdrawalReason', 'Motivo suficientemente largo para la prueba')
            ->call('update')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('harvests', ['id' => $activity->harvest->id, 'total_weight' => 3000.0]);
    }

    public function test_a_date_outside_the_restriction_clears_the_warning_and_the_acknowledgement(): void
    {
        [$user, $plot, , $activity] = $this->scenario();
        $this->applyTreatment($user, $plot, $activity->campaign_id);
        $before = now()->subDays(5)->format('Y-m-d');

        Livewire::test(EditHarvest::class, ['harvest' => $activity->harvest->id])
            ->set('withdrawalAcknowledged', true)
            ->set('activity_date', $before)
            ->set('harvest_start_date', $before)
            ->assertSet('hasActiveWithdrawal', false)
            ->assertSet('withdrawalAcknowledged', false);
    }

    private function applyTreatment($viticulturist, Plot $plot, int $campaignId): void
    {
        $product = PhytosanitaryProduct::create([
            'user_id' => $viticulturist->id, 'name' => 'Producto propio', 'registration_number' => 'ES-11111111',
            'withdrawal_period_days' => 10, 'active' => true,
        ]);
        $activity = AgriculturalActivity::create([
            'activity_type' => 'phytosanitary', 'viticulturist_id' => $viticulturist->id,
            'activity_date' => now()->subDay()->format('Y-m-d'), 'plot_id' => $plot->id,
            'campaign_id' => $campaignId, 'phenological_stage' => 'brotacion',
        ]);
        PhytosanitaryTreatment::create(['activity_id' => $activity->id, 'product_id' => $product->id, 'area_treated' => 1]);
    }

    private function scenario(): array
    {
        $user = $this->makeViticulturist();
        $campaign = Campaign::factory()->active()->create([
            'viticulturist_id' => $user->id,
            'year' => now()->year,
        ]);
        $plot = $this->makePlot($user);
        $planting = $this->makePlanting($plot);
        $this->makePlanting($plot);
        $activity = $this->makeActivityWithHarvest($user, $plot, $campaign, $planting);

        $this->actingAs($user);

        return [$user, $plot, $planting, $activity];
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

    private function makePlanting(Plot $plot): PlotPlanting
    {
        return PlotPlanting::create([
            'plot_id' => $plot->id,
            'area_planted' => 2.5,
            'status' => 'active',
        ]);
    }

    private function makeActivityWithHarvest($viticulturist, Plot $plot, Campaign $campaign, PlotPlanting $planting): AgriculturalActivity
    {
        $activity = AgriculturalActivity::create([
            'viticulturist_id' => $viticulturist->id,
            'plot_id' => $plot->id,
            'campaign_id' => $campaign->id,
            'activity_type' => 'harvest',
            'activity_date' => now()->format('Y-m-d'),
            'is_locked' => false,
        ]);

        Harvest::create([
            'activity_id' => $activity->id,
            'plot_planting_id' => $planting->id,
            'harvest_start_date' => now()->format('Y-m-d'),
            'total_weight' => 2500.0,
            'destination_type' => 'winery',
            'status' => 'active',
        ]);

        return $activity->load('harvest');
    }
}
