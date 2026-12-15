<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\ContainerHistory;
use App\Models\CrewMember;
use App\Models\Harvest;
use App\Models\PlotPlanting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * Moving a harvest to another container from EditHarvest goes through HarvestObserver and
 * ContainerStockService (capacity, stock, state and history). A container may hold several harvests.
 */
class HarvestEditContainerTransferTest extends TestCase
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
    public function test_moving_to_an_own_empty_container_transfers_the_stock_once(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $b = $this->container();
        $harvest = $this->harvest($a);

        $this->edit($harvest, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame($b->id, $harvest->fresh()->container_id);
        $this->assertEquals(0, $a->fresh()->used_capacity);
        $this->assertEquals(1000, $b->fresh()->used_capacity);
        $this->assertSame(0, ContainerCurrentState::where('container_id', $a->id)->where('harvest_id', $harvest->id)->count());
        $this->assertEquals(1000, ContainerCurrentState::where('container_id', $b->id)->where('harvest_id', $harvest->id)->sole()->current_quantity);
        $this->assertEquals(-1000, $this->transfers($a, $harvest)->sole()->quantity);
        $this->assertEquals(1000, $this->transfers($b, $harvest)->sole()->quantity);
    }

    #[DataProvider('roles')]
    public function test_moving_to_a_container_that_already_holds_another_harvest_shares_it_when_it_fits(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $b = $this->container(['capacity' => 3000]);
        $this->harvest($b);
        $harvest = $this->harvest($a);

        $this->edit($harvest, ['container_id' => $b->id])->assertHasNoErrors();

        $this->assertSame($b->id, $harvest->fresh()->container_id);
        $this->assertEquals(2000, $b->fresh()->used_capacity);
        $this->assertEquals(0, $a->fresh()->used_capacity);
        $this->assertSame(2, ContainerCurrentState::where('container_id', $b->id)->count());
    }

    #[DataProvider('roles')]
    public function test_moving_to_a_container_without_enough_capacity_is_rejected_without_side_effects(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $b = $this->container(['capacity' => 1500]);
        $this->harvest($b);
        $harvest = $this->harvest($a);
        $crewMembers = CrewMember::count();
        $history = ContainerHistory::count();

        $this->edit($harvest, ['container_id' => $b->id])->assertHasErrors(['container_id']);

        $this->assertSame($a->id, $harvest->fresh()->container_id);
        $this->assertNull($harvest->fresh()->edited_at);
        $this->assertEquals(1000, $a->fresh()->used_capacity);
        $this->assertEquals(1000, $b->fresh()->used_capacity);
        $this->assertSame($crewMembers, CrewMember::count());
        $this->assertSame($history, ContainerHistory::count());
    }

    #[DataProvider('roles')]
    public function test_foreign_and_missing_containers_are_rejected_without_side_effects(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $foreign = $this->container([], $this->stranger);
        $harvest = $this->harvest($a);
        $crewMembers = CrewMember::count();

        foreach ([$foreign->id, 999999] as $id) {
            $this->edit($harvest, ['container_id' => $id])->assertHasErrors(['container_id']);
        }

        $this->assertSame($a->id, $harvest->fresh()->container_id);
        $this->assertEquals(1000, $a->fresh()->used_capacity);
        $this->assertEquals(0, $foreign->fresh()->used_capacity);
        $this->assertSame($crewMembers, CrewMember::count());
    }

    #[DataProvider('roles')]
    public function test_keeping_the_container_does_not_touch_stock_or_history(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $harvest = $this->harvest($a);
        $history = ContainerHistory::count();

        $this->edit($harvest, ['container_id' => $a->id])->assertHasNoErrors();

        $this->assertSame($a->id, $harvest->fresh()->container_id);
        $this->assertEquals(1000, $a->fresh()->used_capacity);
        $this->assertSame($history, ContainerHistory::count());
        $this->assertNotNull($harvest->fresh()->edited_at);
    }

    #[DataProvider('roles')]
    public function test_changing_weight_and_container_together_moves_the_new_weight(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $b = $this->container();
        $harvest = $this->harvest($a);

        $this->edit($harvest, ['container_id' => $b->id, 'total_weight' => 1200])->assertHasNoErrors();

        $this->assertEquals(0, $a->fresh()->used_capacity);
        $this->assertEquals(1200, $b->fresh()->used_capacity);
        $this->assertEquals(1200, ContainerCurrentState::where('container_id', $b->id)->where('harvest_id', $harvest->id)->sole()->current_quantity);
    }

    #[DataProvider('roles')]
    public function test_changing_only_the_weight_adjusts_the_current_container(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $harvest = $this->harvest($a);

        $this->edit($harvest, ['total_weight' => 1300])->assertHasNoErrors();

        $this->assertSame($a->id, $harvest->fresh()->container_id);
        $this->assertEquals(1300, $a->fresh()->used_capacity);
        $this->assertEquals(1300, ContainerCurrentState::where('container_id', $a->id)->where('harvest_id', $harvest->id)->sole()->current_quantity);
    }

    #[DataProvider('roles')]
    public function test_a_failure_during_the_transfer_rolls_everything_back_and_can_be_retried(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $b = $this->container();
        $harvest = $this->harvest($a);
        $crewMembers = CrewMember::count();
        $history = ContainerHistory::count();
        $fail = true;
        ContainerHistory::creating(function (ContainerHistory $row) use (&$fail, $b) {
            if ($fail && $row->container_id === $b->id) {
                throw new \RuntimeException('forced failure while recording the destination history');
            }
        });

        $component = $this->edit($harvest, ['container_id' => $b->id]);

        $this->assertSame($a->id, $harvest->fresh()->container_id);
        $this->assertNull($harvest->fresh()->edited_at);
        $this->assertEquals(1000, $a->fresh()->used_capacity);
        $this->assertEquals(0, $b->fresh()->used_capacity);
        $this->assertSame(1, ContainerCurrentState::where('container_id', $a->id)->where('harvest_id', $harvest->id)->count());
        $this->assertSame(0, ContainerCurrentState::where('container_id', $b->id)->count());
        $this->assertSame($crewMembers, CrewMember::count());
        $this->assertSame($history, ContainerHistory::count());

        $fail = false;
        $component->call('update')->assertHasNoErrors();

        $this->assertSame($b->id, $harvest->fresh()->container_id);
        $this->assertEquals(0, $a->fresh()->used_capacity);
        $this->assertEquals(1000, $b->fresh()->used_capacity);
    }

    #[DataProvider('roles')]
    public function test_capacity_taken_after_the_form_check_is_enforced_by_the_stock_service(string $role): void
    {
        $this->scenario($role);
        $a = $this->container();
        $b = $this->container(['capacity' => 1500]);
        $harvest = $this->harvest($a);
        $crewMembers = CrewMember::count();
        $history = ContainerHistory::count();
        ContainerHistory::creating(function (ContainerHistory $row) use ($a, $b) {
            if ($row->container_id === $a->id) {
                Container::whereKey($b->id)->update(['used_capacity' => 1000]);
            }
        });

        $this->edit($harvest, ['container_id' => $b->id]);

        $this->assertSame($a->id, $harvest->fresh()->container_id);
        $this->assertNull($harvest->fresh()->edited_at);
        $this->assertEquals(1000, $a->fresh()->used_capacity);
        $this->assertEquals(0, $b->fresh()->used_capacity, 'the interposed write lives inside the rolled-back transaction');
        $this->assertSame(0, ContainerCurrentState::where('container_id', $b->id)->count());
        $this->assertSame($crewMembers, CrewMember::count());
        $this->assertSame($history, ContainerHistory::count());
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

    private function transfers(Container $container, Harvest $harvest)
    {
        return ContainerHistory::where('container_id', $container->id)
            ->where('harvest_id', $harvest->id)->where('operation_type', 'transfer');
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
