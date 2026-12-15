<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\ContainerHistory;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PlotPlanting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * A weight-only edit keeps the physical remainder (current_quantity) plus the legitimate variation,
 * and the container form pre-check uses that same remainder. Tuples: state
 * [current_quantity, available_qty, reserved_qty, sold_qty]; ledger [quantity_after, available_qty,
 * reserved_qty, sold_qty].
 */
class HarvestWeightAdjustSoldStockTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 20)->setTime(10, 0));
    }

    public static function roles(): array
    {
        return ['viticulturist' => ['viticulturist'], 'producer' => ['producer']];
    }

    #[DataProvider('roles')]
    public function test_weight_without_sales_changes_the_stock_by_the_variation(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $h = $this->harvest($a);

        $this->edit($h, ['total_weight' => 1200])->assertHasNoErrors();

        $this->assertSame(1200.0, $this->used($a));
        $this->assertSame([1200.0, 1200.0, 0.0, 0.0], $this->state($a, $h));
        $this->assertSame([1200.0, 1200.0, 0.0, 0.0], $this->ledger($h));

        $this->edit($h, ['total_weight' => 900])->assertHasNoErrors();

        $this->assertSame([900.0, 900.0, 0.0, 0.0], $this->state($a, $h));
        $this->assertSame(['fill:1000', 'adjustment:200', 'adjustment:-300'], $this->history($a, $h));
    }

    #[DataProvider('roles')]
    public function test_weight_increase_after_a_partial_sale_adds_to_the_remainder(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['total_weight' => 1200])->assertHasNoErrors();

        $this->assertSame(800.0, $this->used($a), '600 remaining plus the 200 kg added');
        $this->assertSame([800.0, 800.0, 0.0, 400.0], $this->state($a, $h), 'sold history untouched');
        $this->assertSame([1200.0, 800.0, 0.0, 400.0], $this->ledger($h));
        $this->assertSame(['fill:1000', 'sale:-400', 'adjustment:200'], $this->history($a, $h));
    }

    public function test_weight_reduction_after_a_partial_sale_removes_from_the_remainder(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['total_weight' => 800])->assertHasNoErrors();

        $this->assertSame(400.0, $this->used($a));
        $this->assertSame([400.0, 400.0, 0.0, 400.0], $this->state($a, $h));
        $this->assertSame([800.0, 400.0, 0.0, 400.0], $this->ledger($h));
    }

    public function test_reduction_below_what_was_sold_fails_without_partial_changes(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $history = ContainerHistory::count();
        $stocks = HarvestStock::count();

        $this->edit($h, ['total_weight' => 300]);

        $this->assertSame(1000.0, (float) $h->fresh()->total_weight);
        $this->assertSame(600.0, $this->used($a));
        $this->assertSame([600.0, 600.0, 0.0, 400.0], $this->state($a, $h));
        $this->assertSame([1000.0, 600.0, 0.0, 400.0], $this->ledger($h));
        $this->assertSame([$history, $stocks], [ContainerHistory::count(), HarvestStock::count()]);
    }

    public function test_reservation_without_sale_keeps_it_when_the_weight_changes(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $h = $this->harvest($a);
        $this->sell($h, 300, false);

        $this->edit($h, ['total_weight' => 1200])->assertHasNoErrors();

        $this->assertSame(1200.0, $this->used($a), 'a reservation is not a physical exit');
        $this->assertSame([1200.0, 900.0, 300.0, 0.0], $this->state($a, $h));
        $this->assertSame([1200.0, 900.0, 300.0, 0.0], $this->ledger($h));

        $this->edit($h, ['total_weight' => 200]);

        $this->assertSame(1200.0, (float) $h->fresh()->total_weight, 'below the reserved quantity');
        $this->assertSame([1200.0, 900.0, 300.0, 0.0], $this->state($a, $h));
    }

    public function test_sale_and_reservation_together_keep_both_when_the_weight_changes(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $this->sell($h, 200, false);

        $this->edit($h, ['total_weight' => 1100])->assertHasNoErrors();

        $this->assertSame(700.0, $this->used($a));
        $this->assertSame([700.0, 500.0, 200.0, 400.0], $this->state($a, $h));
        $this->assertSame([1100.0, 500.0, 200.0, 400.0], $this->ledger($h));
    }

    public function test_shared_container_other_harvest_is_untouched(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $x = $this->harvest($a);
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['total_weight' => 1200])->assertHasNoErrors();

        $this->assertSame(1800.0, $this->used($a), 'X 1000 + H 600 + 200');
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($a, $x));
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->ledger($x));
        $this->assertSame([800.0, 800.0, 0.0, 400.0], $this->state($a, $h));
    }

    public function test_fully_sold_harvest_gets_only_the_added_weight_as_stock(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $h = $this->harvest($a);
        $this->sell($h, 1000);

        $this->edit($h, ['total_weight' => 1200])->assertHasNoErrors();

        $this->assertSame(200.0, $this->used($a));
        $this->assertSame([200.0, 200.0, 0.0, 1000.0], $this->state($a, $h));
        $this->assertSame([1200.0, 200.0, 0.0, 1000.0], $this->ledger($h));
    }

    public function test_weight_increase_beyond_the_container_capacity_is_rejected_without_side_effects(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container(['capacity' => 1100]);
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $stocks = HarvestStock::count();

        $this->edit($h, ['total_weight' => 1700]);

        $this->assertSame(1000.0, (float) $h->fresh()->total_weight, '600 + 700 does not fit in 1100');
        $this->assertSame(600.0, $this->used($a));
        $this->assertSame([600.0, 600.0, 0.0, 400.0], $this->state($a, $h));
        $this->assertSame($stocks, HarvestStock::count());
    }

    public function test_sale_then_weight_then_transfer_conserves_the_physical_stock(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['total_weight' => 1200])->assertHasNoErrors();
        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame([0.0, 800.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([800.0, 800.0, 0.0, 0.0], $this->state($b, $h));
        $this->assertSame([1200.0, 800.0, 0.0, 400.0], $this->ledger($h));
        $this->assertSame(['transfer:800'], $this->history($b, $h));
    }

    public function test_sale_then_transfer_then_weight_conserves_the_physical_stock(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();
        $this->edit($h, ['total_weight' => 1200])->assertHasNoErrors();

        $this->assertSame([0.0, 800.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([800.0, 800.0, 0.0, 0.0], $this->state($b, $h));
        $this->assertSame([1200.0, 800.0, 0.0, 400.0], $this->ledger($h));
        $this->assertSame(['transfer:600', 'adjustment:200'], $this->history($b, $h));
    }

    public function test_history_failure_rolls_back_the_weight_change_and_the_retry_applies_it_once(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $fail = true;
        ContainerHistory::creating(function (ContainerHistory $row) use (&$fail) {
            if ($fail && $row->operation_type === 'adjustment') {
                throw new \RuntimeException('forced');
            }
        });
        $stocks = HarvestStock::count();

        $component = $this->edit($h, ['total_weight' => 1200]);

        $this->assertSame(1000.0, (float) $h->fresh()->total_weight);
        $this->assertSame(600.0, $this->used($a));
        $this->assertSame([600.0, 600.0, 0.0, 400.0], $this->state($a, $h));
        $this->assertSame($stocks, HarvestStock::count());

        $fail = false;
        $component->call('update');

        $this->assertSame(800.0, $this->used($a));
        $this->assertSame([800.0, 800.0, 0.0, 400.0], $this->state($a, $h));
        $this->assertSame(['fill:1000', 'sale:-400', 'adjustment:200'], $this->history($a, $h));
    }

    public function test_without_a_state_row_the_remainder_comes_from_the_ledger(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $h = $this->harvest($a);
        $this->sell($h, 400);
        ContainerCurrentState::where('harvest_id', $h->id)->delete();

        $h->fresh()->update(['total_weight' => 800]);

        $this->assertSame(400.0, $this->used($a));
        $this->assertSame([800.0, 400.0, 0.0, 400.0], $this->ledger($h));
    }

    public function test_form_check_accepts_a_destination_that_fits_the_remainder_but_not_the_total_weight(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 700]);
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame($b->id, $h->fresh()->container_id);
        $this->assertSame([0.0, 600.0], [$this->used($a), $this->used($b)]);
    }

    public function test_form_check_rejects_a_destination_without_room_for_the_remainder(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 500]);
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['container_id' => $b->id])->assertHasErrors(['container_id']);

        $this->assertSame($a->id, $h->fresh()->container_id);
        $this->assertSame([600.0, 0.0], [$this->used($a), $this->used($b)]);
    }

    public function test_form_check_with_a_fully_sold_harvest_accepts_a_full_destination(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 10]);
        $h = $this->harvest($a);
        $this->sell($h, 1000);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame($b->id, $h->fresh()->container_id);
    }

    public function test_form_check_with_a_reservation_counts_the_whole_weight(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 800]);
        $h = $this->harvest($a);
        $this->sell($h, 300, false);

        $this->edit($h, ['container_id' => $b->id])->assertHasErrors(['container_id']);

        $this->assertSame($a->id, $h->fresh()->container_id);
    }

    public function test_form_check_with_weight_and_container_uses_the_resulting_remainder(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 800]);
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['container_id' => $b->id, 'total_weight' => 1200])->assertHasNoErrors();

        $this->assertSame(800.0, $this->used($b), '600 remaining + 200 fits exactly');
    }

    public function test_form_check_counts_the_weight_added_in_the_same_edit(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 700]);
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['container_id' => $b->id, 'total_weight' => 1200])->assertHasErrors(['container_id']);

        $this->assertSame($a->id, $h->fresh()->container_id);
        $this->assertSame(1000.0, (float) $h->fresh()->total_weight);
        $this->assertSame([600.0, 0.0], [$this->used($a), $this->used($b)]);
    }

    public function test_form_check_on_a_shared_container_uses_only_this_harvests_remainder(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 700]);
        $this->harvest($a);
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame([1000.0, 600.0], [$this->used($a), $this->used($b)]);
    }

    public function test_tampered_client_state_does_not_bypass_the_capacity_check(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 500]);
        $h = $this->harvest($a);
        $this->sell($h, 400);

        try {
            $this->edit($h, ['original_container_id' => $b->id]);
            $this->fail('original_container_id is locked against the client');
        } catch (\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException) {
            $this->assertTrue(true);
        }

        $this->edit($h, ['container_id' => $b->id])->assertHasErrors(['container_id']);

        $this->assertSame($a->id, $h->fresh()->container_id);
        $this->assertSame(0.0, $this->used($b));
    }

    public function test_a_sale_between_the_form_load_and_the_write_is_taken_into_account(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 700]);
        $h = $this->harvest($a);
        $component = Livewire::test(EditHarvest::class, ['harvest' => $h->id])
            ->set('workType', 'individual')->set('crew_member_id', $this->owner->id)
            ->set('container_id', $b->id)->set('edit_notes', 'Motivo de la edicion legitima');
        $this->sell($h, 400);

        $component->call('update')->assertHasNoErrors();

        $this->assertSame([0.0, 600.0], [$this->used($a), $this->used($b)]);
    }

    private function sell(Harvest $harvest, float $quantity, bool $delivered = true): void
    {
        $invoice = Invoice::factory()->create(['user_id' => $this->owner->id, 'delivery_status' => $delivered ? 'delivered' : 'pending']);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'harvest_id' => $harvest->id, 'quantity' => $quantity, 'concept_type' => 'harvest']);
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

    private function ledger(Harvest $harvest): array
    {
        $stock = HarvestStock::where('harvest_id', $harvest->id)->orderByDesc('id')->first();

        return [(float) $stock->quantity_after, (float) $stock->available_qty, (float) $stock->reserved_qty, (float) $stock->sold_qty];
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

    private function container(array $attrs = [], $user = null): Container
    {
        return Container::create($attrs + [
            'user_id' => ($user ?? $this->owner)->id, 'name' => 'Cuba '.uniqid(), 'capacity' => 5000,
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
