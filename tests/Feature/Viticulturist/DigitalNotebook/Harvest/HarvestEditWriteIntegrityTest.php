<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\Container;
use App\Models\CrewMember;
use App\Models\Harvest;
use App\Models\Plot;
use App\Models\PlotPlanting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

/**
 * SEG-HARVEST-EDIT-INTEGRITY unit A and B: the container baseline comes from the database,
 * and plot/planting/container are re-checked inside the write transaction.
 */
class HarvestEditWriteIntegrityTest extends TestCase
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
    public function test_original_container_id_cannot_be_set_from_the_client(string $role): void
    {
        $this->scenario($role);
        $mine = $this->harvest();
        $filled = $this->container(['used_capacity' => 100]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(EditHarvest::class, ['harvest' => $mine->id])->set('original_container_id', $filled->id);
    }

    #[DataProvider('roles')]
    public function test_a_container_without_room_is_rejected_when_the_database_baseline_differs_from_the_stale_component(string $role): void
    {
        $this->scenario($role);
        $mine = $this->harvest();
        $filled = $this->container(['capacity' => 500]);
        $current = $this->container();
        Harvest::whereKey($mine->id)->update(['container_id' => $filled->id]);
        $component = Livewire::test(EditHarvest::class, ['harvest' => $mine->id]);
        Harvest::whereKey($mine->id)->update(['container_id' => $current->id]);
        $crewMembers = CrewMember::count();

        $this->fill($component)->set('container_id', $filled->id)->call('update')->assertHasErrors(['container_id']);

        $this->assertSame($current->id, Harvest::findOrFail($mine->id)->container_id);
        $this->assertNull(Harvest::findOrFail($mine->id)->edited_at);
        $this->assertSame($crewMembers, CrewMember::count());
    }

    #[DataProvider('roles')]
    public function test_keeping_the_container_the_database_already_holds_is_not_rejected(string $role): void
    {
        $this->scenario($role);
        $mine = $this->harvest();
        $filled = $this->container(['used_capacity' => 100]);
        Harvest::whereKey($mine->id)->update(['container_id' => $filled->id]);

        $component = Livewire::test(EditHarvest::class, ['harvest' => $mine->id]);
        $this->fill($component)->call('update')->assertHasNoErrors();

        $this->assertNotNull(Harvest::findOrFail($mine->id)->edited_at);
    }

    #[DataProvider('roles')]
    public function test_a_rejected_container_creates_no_side_effects(string $role): void
    {
        $this->scenario($role);
        $mine = $this->harvest();
        $filled = $this->container(['capacity' => 500]);
        $foreign = $this->container([], $this->stranger);
        $crewMembers = CrewMember::count();

        foreach ([$filled->id, $foreign->id, 999999] as $id) {
            $component = Livewire::test(EditHarvest::class, ['harvest' => $mine->id]);
            $this->fill($component)->set('container_id', $id)->call('update')->assertHasErrors(['container_id']);
        }

        $this->assertSame($crewMembers, CrewMember::count());
        $this->assertNull(Harvest::findOrFail($mine->id)->container_id);
        $this->assertNull(Harvest::findOrFail($mine->id)->edited_at);
    }

    #[DataProvider('roles')]
    public function test_a_plot_reassigned_after_its_check_is_not_written(string $role): void
    {
        $this->scenario($role);
        $mine = $this->harvest();
        [$second, $planting] = $this->secondPlot();
        $component = $this->fill(Livewire::test(EditHarvest::class, ['harvest' => $mine->id]))
            ->set('plot_id', (string) $second->id)->set('plot_planting_id', $planting->id);
        $this->afterPlotCheck($second, fn () => Plot::whereKey($second->id)->update(['viticulturist_id' => $this->stranger->id]));
        $crewMembers = CrewMember::count();

        $component->call('update')->assertForbidden();

        $this->assertSame($this->plot->id, $mine->activity->fresh()->plot_id);
        $this->assertNull(Harvest::findOrFail($mine->id)->edited_at);
        $this->assertSame($crewMembers, CrewMember::count());
    }

    #[DataProvider('roles')]
    public function test_a_planting_moved_to_another_plot_after_validation_is_not_written(string $role): void
    {
        $this->scenario($role);
        $mine = $this->harvest();
        [$second, $planting] = $this->secondPlot();
        $component = $this->fill(Livewire::test(EditHarvest::class, ['harvest' => $mine->id]))
            ->set('plot_id', (string) $second->id)->set('plot_planting_id', $planting->id);
        $this->afterPlotCheck($second, fn () => PlotPlanting::whereKey($planting->id)->update(['plot_id' => $this->plot->id]));
        $crewMembers = CrewMember::count();

        $component->call('update')->assertHasErrors(['plot_planting_id']);

        $this->assertSame($this->plot->id, $mine->activity->fresh()->plot_id);
        $this->assertNull(Harvest::findOrFail($mine->id)->edited_at);
        $this->assertSame($crewMembers, CrewMember::count());
    }

    #[DataProvider('roles')]
    public function test_the_write_transaction_locks_harvest_activity_plot_and_planting_in_that_order(string $role): void
    {
        $this->scenario($role);
        $mine = $this->harvest();
        $component = $this->fill(Livewire::test(EditHarvest::class, ['harvest' => $mine->id]));
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'for update')) {
                $queries[] = $query->sql;
            }
        });

        $component->call('update');

        $tables = array_map(fn ($sql) => preg_match('/from `(\w+)`/', $sql, $m) ? $m[1] : $sql, $queries);
        $inTransaction = array_slice($tables, array_search('plots', $tables, true) - 2);
        $this->assertSame(['harvests', 'agricultural_activities', 'plots', 'plot_plantings'], array_slice($inTransaction, 0, 4));
    }

    private function afterPlotCheck(Plot $plot, \Closure $interpose): void
    {
        $done = false;
        Gate::after(function ($user, $ability, $result, $arguments) use (&$done, $plot, $interpose) {
            if (! $done && $ability === 'update' && ($arguments[0] ?? null) instanceof Plot && $arguments[0]->is($plot)) {
                $done = true;
                $interpose();
            }
        });
    }

    private function secondPlot(): array
    {
        $second = Plot::factory()->forViticulturist($this->owner)->create(['active' => true]);
        $planting = PlotPlanting::create(['plot_id' => $second->id, 'area_planted' => 1.0, 'status' => 'active']);

        return [$second, $planting];
    }

    private function fill($component)
    {
        return $component->set('workType', 'individual')->set('crew_member_id', $this->stranger->id)
            ->set('edit_notes', 'Motivo de la edicion legitima');
    }

    private function container(array $attrs = [], $user = null): Container
    {
        return Container::create($attrs + [
            'user_id' => ($user ?? $this->owner)->id, 'name' => 'Cuba '.uniqid(), 'capacity' => 5000,
            'unit' => 'kg', 'used_capacity' => 0, 'wine_volume_liters' => 0, 'quantity' => 1,
            'unit_of_measurement_id' => 1, 'type_id' => 1, 'material_id' => 1, 'archived' => false,
        ]);
    }

    private function harvest(): Harvest
    {
        $planting = PlotPlanting::where('plot_id', $this->plot->id)->sole();
        Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $this->plot->id)->set('plot_planting_id', $planting->id)
            ->set('activity_date', '2026-05-20')->set('harvest_start_date', '2026-05-20')
            ->set('total_weight', 1000)->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')->set('crew_member_id', $this->owner->id)
            ->call('save')->assertHasNoErrors();

        return Harvest::whereHas('activity', fn ($q) => $q->where('viticulturist_id', $this->owner->id))->latest('id')->firstOrFail();
    }
}
