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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * ContainerStockService moves only the physical remainder (ContainerCurrentState.current_quantity)
 * when a harvest with sold or reserved quantity changes container. State tuples are
 * [current_quantity, available_qty, reserved_qty, sold_qty]; ledger tuples are
 * [quantity_after, available_qty, reserved_qty, sold_qty].
 */
class HarvestContainerTransferSoldStockTest extends TestCase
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
    public function test_without_sales_the_whole_weight_moves_and_the_books_balance(string $role): void
    {
        $this->scenario($role);
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame([0.0, 1000.0], [$this->used($a), $this->used($b)]);
        $this->assertNull($this->state($a, $h));
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($b, $h));
        $this->assertSame(['fill:1000', 'transfer:-1000'], $this->history($a, $h));
        $this->assertSame(['transfer:1000'], $this->history($b, $h));
    }

    #[DataProvider('roles')]
    public function test_partial_sale_moves_only_the_physical_remainder(string $role): void
    {
        $this->scenario($role);
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $this->assertSame(600.0, $this->used($a));
        Log::spy();

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame($b->id, $h->fresh()->container_id);
        $this->assertSame(1000.0, (float) $h->fresh()->total_weight, 'total_weight keeps the harvested weight');
        $this->assertSame([0.0, 600.0], [$this->used($a), $this->used($b)]);
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($m) => str_contains((string) $m, 'decrementUsedCapacity truncado')), \Mockery::any()]);
        $this->assertNull($this->state($a, $h));
        $this->assertSame([600.0, 600.0, 0.0, 0.0], $this->state($b, $h));
        $this->assertSame([1000.0, 600.0, 0.0, 400.0], $this->ledger($h), 'the sale stays in the ledger');
        $this->assertSame(['fill:1000', 'sale:-400', 'transfer:-600'], $this->history($a, $h));
        $this->assertSame(['transfer:600'], $this->history($b, $h));
    }

    public function test_fully_sold_harvest_moves_nothing_and_creates_no_occupancy(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 1000);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame($b->id, $h->fresh()->container_id);
        $this->assertSame([0.0, 0.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([0.0, 0.0, 0.0, 0.0], $this->state($b, $h));
        $this->assertSame([1000.0, 0.0, 0.0, 1000.0], $this->ledger($h));
        $this->assertSame(['transfer:0'], $this->history($b, $h));
    }

    public function test_reservation_moves_the_whole_weight_because_it_is_not_a_physical_exit(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 300, false);
        $this->assertSame(1000.0, $this->used($a));

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame([0.0, 1000.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([1000.0, 700.0, 300.0, 0.0], $this->state($b, $h));
        $this->assertNull($this->state($a, $h));
        $this->assertSame([1000.0, 700.0, 300.0, 0.0], $this->ledger($h));
    }

    public function test_sale_and_reservation_together_move_the_remainder_and_keep_the_reservation(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $this->sell($h, 200, false);
        $this->assertSame(600.0, $this->used($a));

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame([0.0, 600.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([600.0, 400.0, 200.0, 0.0], $this->state($b, $h));
        $this->assertSame([1000.0, 400.0, 200.0, 400.0], $this->ledger($h));
    }

    public function test_shared_container_without_sales_keeps_the_other_harvest_intact_and_leaves_a_zeroed_state(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $x = $this->harvest($a);
        $h = $this->harvest($a);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame([1000.0, 1000.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($a, $x));
        $this->assertSame([0.0, 0.0, 0.0, 0.0], $this->state($a, $h));
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($b, $h));
    }

    public function test_shared_container_with_a_sale_keeps_the_capacity_of_the_other_harvest(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $x = $this->harvest($a);
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $this->assertSame(1600.0, $this->used($a));

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame(1000.0, $this->used($a), 'only the 1000 kg of X remain');
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($a, $x));
        $this->assertSame(600.0, $this->used($b));
        $this->assertSame([0.0, 0.0, 0.0, 400.0], $this->state($a, $h), 'sold history stays in the origin row');
        $this->assertSame([600.0, 600.0, 0.0, 0.0], $this->state($b, $h), 'and is not copied to the destination');
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->ledger($x));
        $this->assertSame([1000.0, 600.0, 0.0, 400.0], $this->ledger($h));
    }

    public function test_shared_container_with_a_reservation_moves_the_reservation_instead_of_duplicating_it(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $this->harvest($a);
        $h = $this->harvest($a);
        $this->sell($h, 300, false);

        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame([0.0, 0.0, 0.0, 0.0], $this->state($a, $h));
        $this->assertSame([1000.0, 700.0, 300.0, 0.0], $this->state($b, $h));
        $this->assertSame([1000.0, 1000.0], [$this->used($a), $this->used($b)]);
    }

    public function test_selling_the_other_harvest_after_the_transfer_leaves_its_remainder_in_the_container(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $x = $this->harvest($a);
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->sell($x, 700);

        $this->assertSame([300.0, 300.0, 0.0, 700.0], $this->state($a, $x));
        $this->assertSame(300.0, $this->used($a), 'X still holds 300 kg');
        $this->assertSame(600.0, $this->used($b));
    }

    public function test_selling_the_remainder_after_the_transfer_empties_the_destination(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $this->edit($h, ['container_id' => $b->id])->assertHasNoErrors();

        $this->sell($h->fresh(), 600);

        $this->assertSame([1000.0, 0.0, 0.0, 1000.0], $this->ledger($h));
        $this->assertSame(0.0, $this->used($b), 'everything is sold and nothing is left in the destination');
        $this->assertSame([0.0, 0.0, 0.0, 600.0], $this->state($b, $h));
    }

    public function test_weight_and_container_changed_after_a_sale_move_the_resulting_physical_stock(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $this->edit($h, ['container_id' => $b->id, 'total_weight' => 1200])->assertHasNoErrors();

        $this->assertSame([0.0, 800.0], [$this->used($a), $this->used($b)], '600 remaining plus the 200 kg added');
        $this->assertSame([800.0, 800.0, 0.0, 0.0], $this->state($b, $h));
        $this->assertSame([1200.0, 800.0, 0.0, 400.0], $this->ledger($h));
        $this->assertSame(['fill:1000', 'sale:-400', 'transfer:-600'], $this->history($a, $h));
        $this->assertSame(['transfer:800'], $this->history($b, $h));
    }

    public function test_weight_reduction_below_what_was_sold_fails_in_a_controlled_way(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $history = ContainerHistory::count();
        $stocks = HarvestStock::count();

        $this->edit($h, ['container_id' => $b->id, 'total_weight' => 300]);

        $this->assertSame($a->id, $h->fresh()->container_id);
        $this->assertSame(1000.0, (float) $h->fresh()->total_weight);
        $this->assertSame([600.0, 0.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([600.0, 600.0, 0.0, 400.0], $this->state($a, $h));
        $this->assertSame($history, ContainerHistory::count());
        $this->assertSame($stocks, HarvestStock::count());
    }

    public function test_weight_reduction_below_what_is_reserved_fails_in_a_controlled_way(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 300, false);

        $this->edit($h, ['container_id' => $b->id, 'total_weight' => 200]);

        $this->assertSame($a->id, $h->fresh()->container_id);
        $this->assertSame([1000.0, 0.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([1000.0, 700.0, 300.0, 0.0], $this->state($a, $h));
    }

    public function test_destination_fitting_the_remainder_but_not_the_total_weight_is_accepted_by_the_service(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 700]);
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $h->fresh()->update(['container_id' => $b->id]);

        $this->assertSame($b->id, $h->fresh()->container_id, '600 kg fit in 700');
        $this->assertSame([0.0, 600.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([600.0, 600.0, 0.0, 0.0], $this->state($b, $h));
    }

    public function test_destination_without_room_for_the_remainder_is_rejected_without_side_effects(): void
    {
        $this->scenario('viticulturist');
        $a = $this->container();
        $b = $this->container(['capacity' => 500]);
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $history = ContainerHistory::count();

        try {
            $h->fresh()->update(['container_id' => $b->id]);
            $this->fail('the 600 kg remainder does not fit in 500');
        } catch (\Exception $e) {
            $this->assertStringContainsString('no tiene capacidad suficiente', $e->getMessage());
        }

        $this->assertSame($a->id, $h->fresh()->container_id);
        $this->assertSame([600.0, 0.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([600.0, 600.0, 0.0, 400.0], $this->state($a, $h));
        $this->assertNull($this->state($b, $h));
        $this->assertSame($history, ContainerHistory::count());
    }

    public function test_failure_after_a_sale_rolls_back_and_the_retry_moves_the_remainder_once(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);
        $fail = true;
        ContainerHistory::creating(function (ContainerHistory $row) use (&$fail, $b) {
            if ($fail && $row->container_id === $b->id) {
                throw new \RuntimeException('forced');
            }
        });
        $history = ContainerHistory::count();

        $component = $this->edit($h, ['container_id' => $b->id]);

        $this->assertSame($a->id, $h->fresh()->container_id);
        $this->assertSame([600.0, 0.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([600.0, 600.0, 0.0, 400.0], $this->state($a, $h));
        $this->assertNull($this->state($b, $h));
        $this->assertSame($history, ContainerHistory::count());

        $fail = false;
        $component->call('update');

        $this->assertSame($b->id, $h->fresh()->container_id);
        $this->assertSame([0.0, 600.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([600.0, 600.0, 0.0, 0.0], $this->state($b, $h));
        $this->assertSame(['transfer:600'], $this->history($b, $h));
    }

    public function test_without_a_state_row_the_remainder_comes_from_the_ledger(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);
        ContainerCurrentState::where('container_id', $a->id)->where('harvest_id', $h->id)->delete();

        $h->fresh()->update(['container_id' => $b->id]);

        $this->assertSame(600.0, $this->used($b));
        $this->assertSame([600.0, 600.0, 0.0, 0.0], $this->state($b, $h));
    }

    public function test_opposite_transfers_lock_the_containers_in_ascending_id_order(): void
    {
        $this->scenario('viticulturist');
        [$low, $high] = [$this->container(), $this->container()];
        $fromHigh = $this->harvest($high);
        $fromLow = $this->harvest($low);

        $locked = [];
        DB::listen(function ($query) use (&$locked) {
            if (str_contains($query->sql, 'from `containers`') && str_contains($query->sql, 'for update')) {
                $locked[] = $query->bindings[0];
            }
        });

        foreach ([[$fromHigh, $low], [$fromLow, $high]] as [$harvest, $target]) {
            $locked = [];

            $harvest->fresh()->update(['container_id' => $target->id]);

            $this->assertSame([$low->id, $high->id], array_slice($locked, 0, 2));
        }
    }

    public function test_the_stock_service_alone_moves_the_remainder(): void
    {
        $this->scenario('viticulturist');
        [$a, $b] = [$this->container(), $this->container()];
        $h = $this->harvest($a);
        $this->sell($h, 400);

        $h->fresh()->update(['container_id' => $b->id]);

        $this->assertSame([0.0, 600.0], [$this->used($a), $this->used($b)]);
        $this->assertSame([600.0, 600.0, 0.0, 0.0], $this->state($b, $h));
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
