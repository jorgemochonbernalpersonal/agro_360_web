<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\ContainerHistory;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\PlotPlanting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * Definitive contract: weight and container edits never persist accounting that cannot be proven.
 * Without a stock ledger, or with an impossible (negative) physical state, the whole edit is rejected
 * and nothing changes: harvest, ledger, container state, capacity and history.
 */
class HarvestStockFailClosedTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 20)->setTime(10, 0));
        $this->scenario('viticulturist');
    }

    // ─── Case A: missing ledger ──────────────────────────────────────────────

    public function test_weight_change_without_a_ledger_is_rejected_and_leaves_no_trace(): void
    {
        $a = $this->container();
        $h = $this->ledgerless($this->harvest($a));
        $before = $this->snapshot($h, [$a]);

        $this->edit($h, ['total_weight' => 1200])
            ->assertDispatched('toast', fn ($name, $params) => $params['type'] === 'error'
                && ! str_contains($params['message'], '#'));

        $this->assertSame($before, $this->snapshot($h, [$a]));
    }

    public function test_weight_change_with_a_legitimate_ledger_is_still_accepted(): void
    {
        $a = $this->container();
        $h = $this->harvest($a);

        $this->edit($h, ['total_weight' => 1200])->assertHasNoErrors();

        $this->assertSame(1200.0, (float) $h->fresh()->total_weight);
        $this->assertSame(1200.0, $this->used($a));
        $this->assertSame([1200.0, 1200.0, 0.0, 0.0], $this->state($a, $h));
        $this->assertSame(['initial', 'adjustment'], HarvestStock::where('harvest_id', $h->id)->orderBy('id')->pluck('movement_type')->all());
    }

    public function test_container_transfer_without_a_ledger_is_rejected_and_leaves_no_trace(): void
    {
        $a = $this->container();
        $b = $this->container();
        $h = $this->ledgerless($this->harvest($a));
        $before = $this->snapshot($h, [$a, $b]);

        $this->edit($h, ['container_id' => $b->id]);

        $this->assertSame($before, $this->snapshot($h, [$a, $b]));
    }

    public function test_weight_and_container_change_without_a_ledger_is_rejected_and_leaves_no_trace(): void
    {
        $a = $this->container();
        $b = $this->container();
        $h = $this->ledgerless($this->harvest($a));
        $before = $this->snapshot($h, [$a, $b]);

        $this->edit($h, ['total_weight' => 1200, 'container_id' => $b->id]);

        $this->assertSame($before, $this->snapshot($h, [$a, $b]));
    }

    public function test_the_service_rejects_a_ledgerless_adjustment_with_a_controlled_exception(): void
    {
        $a = $this->container();
        $h = $this->ledgerless($this->harvest($a));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('/libro de stock/i');

        app(\App\Services\ContainerStockService::class)->adjustWeight($h, 1000.0, 1200.0);
    }

    // ─── Case B: impossible physical state ───────────────────────────────────

    public function test_transfer_with_a_negative_state_is_rejected_and_leaves_no_trace(): void
    {
        $a = $this->container();
        $b = $this->container();
        $h = $this->harvest($a);
        $this->corrupt($a, $h, -50);
        $before = $this->snapshot($h, [$a, $b]);

        $this->edit($h, ['container_id' => $b->id]);

        $this->assertSame($before, $this->snapshot($h, [$a, $b]));
    }

    public function test_weight_increase_with_a_negative_state_is_rejected_and_leaves_no_trace(): void
    {
        $a = $this->container();
        $h = $this->harvest($a);
        $this->corrupt($a, $h, -50);
        $before = $this->snapshot($h, [$a]);

        $this->edit($h, ['total_weight' => 1200]);

        $this->assertSame($before, $this->snapshot($h, [$a]));
    }

    public function test_weight_reduction_with_a_negative_state_is_rejected_and_leaves_no_trace(): void
    {
        $a = $this->container();
        $h = $this->harvest($a);
        $this->corrupt($a, $h, -50);
        $before = $this->snapshot($h, [$a]);

        $this->edit($h, ['total_weight' => 980]);

        $this->assertSame($before, $this->snapshot($h, [$a]));
    }

    public function test_weight_and_container_change_with_a_negative_state_is_rejected_and_leaves_no_trace(): void
    {
        $a = $this->container();
        $b = $this->container();
        $h = $this->harvest($a);
        $this->corrupt($a, $h, -50);
        $before = $this->snapshot($h, [$a, $b]);

        $this->edit($h, ['total_weight' => 1200, 'container_id' => $b->id]);

        $this->assertSame($before, $this->snapshot($h, [$a, $b]));
    }

    public function test_a_negative_remainder_derived_from_the_ledger_is_rejected(): void
    {
        $a = $this->container();
        $b = $this->container();
        $h = $this->harvest($a);
        ContainerCurrentState::where('container_id', $a->id)->where('harvest_id', $h->id)->delete();
        HarvestStock::where('harvest_id', $h->id)->update(['sold_qty' => 1100, 'available_qty' => 0]);
        $before = $this->snapshot($h, [$a, $b]);

        $this->edit($h, ['container_id' => $b->id]);

        $this->assertSame($before, $this->snapshot($h, [$a, $b]));
    }

    public function test_a_rounding_sized_negative_is_treated_as_zero(): void
    {
        $a = $this->container();
        $b = $this->container();
        $h = $this->harvest($a);
        $this->corrupt($a, $h, -0.0005);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame($b->id, $h->fresh()->container_id);
    }

    public function test_a_ledger_remainder_of_one_thousandth_below_zero_is_rounding_not_a_defect(): void
    {
        $a = $this->container();
        $b = $this->container();
        $h = $this->harvest($a);
        ContainerCurrentState::where('container_id', $a->id)->where('harvest_id', $h->id)->delete();
        HarvestStock::where('harvest_id', $h->id)->update(['sold_qty' => 1000.001]);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame($b->id, $h->fresh()->container_id);
    }

    public function test_a_correct_state_with_zero_remainder_still_transfers_nothing_without_error(): void
    {
        $a = $this->container();
        $b = $this->container();
        $h = $this->harvest($a);
        $this->soldEverything($a, $h);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame($b->id, $h->fresh()->container_id);
        $this->assertSame(0.0, $this->used($b));
    }

    // ─── Shared container, rollback and retry ────────────────────────────────

    public function test_a_rejected_edit_does_not_touch_the_other_harvest_of_a_shared_container(): void
    {
        $a = $this->container();
        $b = $this->container();
        $other = $this->harvest($a);
        $h = $this->harvest($a);
        $this->corrupt($a, $h, -50);
        $before = $this->snapshot($other, [$a, $b]) + ['mine' => $this->snapshot($h, [$a, $b])];

        $this->edit($h, ['container_id' => $b->id]);

        $this->assertSame($before, $this->snapshot($other, [$a, $b]) + ['mine' => $this->snapshot($h, [$a, $b])]);
    }

    public function test_after_regularising_the_state_the_same_edit_succeeds_once(): void
    {
        $a = $this->container();
        $b = $this->container();
        $h = $this->harvest($a);
        $this->corrupt($a, $h, -50);

        $this->edit($h, ['container_id' => $b->id]);
        $this->assertSame($a->id, $h->fresh()->container_id);

        $this->corrupt($a, $h, 1000);
        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame([0.0, 1000.0], [$this->used($a), $this->used($b)]);
        $this->assertSame(['fill:1000', 'transfer:-1000'], $this->history($a, $h));
        $this->assertSame(['transfer:1000'], $this->history($b, $h));
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function snapshot(Harvest $harvest, array $containers): array
    {
        return [
            'weight' => (float) $harvest->fresh()->total_weight,
            'container' => $harvest->fresh()->container_id,
            'ledger' => HarvestStock::where('harvest_id', $harvest->id)->orderBy('id')->get()
                ->map(fn ($r) => [$r->movement_type, (float) $r->quantity_after, (float) $r->available_qty, (float) $r->sold_qty])->all(),
            'used' => array_map(fn (Container $c) => $this->used($c), $containers),
            'states' => array_map(fn (Container $c) => $this->state($c, $harvest), $containers),
            'history' => array_map(fn (Container $c) => $this->history($c, $harvest), $containers),
        ];
    }

    private function ledgerless(Harvest $harvest): Harvest
    {
        HarvestStock::where('harvest_id', $harvest->id)->delete();

        return $harvest;
    }

    private function soldEverything(Container $container, Harvest $harvest): void
    {
        ContainerCurrentState::where('container_id', $container->id)->where('harvest_id', $harvest->id)
            ->update(['current_quantity' => 0, 'available_qty' => 0, 'sold_qty' => 1000]);
        HarvestStock::where('harvest_id', $harvest->id)->update(['sold_qty' => 1000, 'available_qty' => 0]);
        $container->update(['used_capacity' => 0]);
    }

    private function corrupt(Container $container, Harvest $harvest, float $quantity): void
    {
        ContainerCurrentState::where('container_id', $container->id)->where('harvest_id', $harvest->id)
            ->update(['current_quantity' => $quantity]);
    }

    private function used(Container $container): float
    {
        return (float) $container->fresh()->used_capacity;
    }

    private function state(Container $container, Harvest $harvest): ?array
    {
        $state = ContainerCurrentState::where('container_id', $container->id)->where('harvest_id', $harvest->id)->first();

        return $state ? [(float) $state->current_quantity, (float) $state->available_qty, (float) $state->reserved_qty, (float) $state->sold_qty] : null;
    }

    private function history(Container $container, Harvest $harvest): array
    {
        return ContainerHistory::where('container_id', $container->id)->where('harvest_id', $harvest->id)->orderBy('id')
            ->get()->map(fn ($row) => $row->operation_type.':'.(float) $row->quantity)->all();
    }

    private function edit(Harvest $harvest, array $props)
    {
        $component = Livewire::test(EditHarvest::class, ['harvest' => $harvest->id])
            ->set('workType', 'individual')->set('crew_member_id', $this->owner->id);
        foreach ($props as $name => $value) {
            $component->set($name, $value);
        }

        return $component->set('edit_notes', 'Motivo de la edicion legitima')->call('update');
    }

    private function container(): Container
    {
        return Container::create([
            'user_id' => $this->owner->id, 'name' => 'Cuba '.uniqid(), 'capacity' => 5000,
            'unit' => 'kg', 'used_capacity' => 0, 'wine_volume_liters' => 0, 'quantity' => 1,
            'unit_of_measurement_id' => 1, 'type_id' => 1, 'material_id' => 1, 'archived' => false,
        ]);
    }

    private function harvest(Container $container): Harvest
    {
        $planting = PlotPlanting::where('plot_id', $this->plot->id)->sole();
        Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->plot->id)->set('plot_planting_id', $planting->id)
            ->set('activity_date', '2026-05-20')->set('harvest_start_date', '2026-05-20')
            ->set('container_id', $container->id)
            ->set('total_weight', 1000)->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')->set('crew_member_id', $this->owner->id)
            ->call('save')->assertHasNoErrors();

        return Harvest::whereHas('activity', fn ($q) => $q->where('viticulturist_id', $this->owner->id))->latest('id')->firstOrFail();
    }
}
