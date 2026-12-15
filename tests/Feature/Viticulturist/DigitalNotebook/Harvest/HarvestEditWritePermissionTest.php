<?php

namespace Tests\Feature\Viticulturist\DigitalNotebook\Harvest;

use App\Livewire\Viticulturist\DigitalNotebook\CreateHarvest;
use App\Livewire\Viticulturist\DigitalNotebook\EditHarvest;
use App\Models\AgriculturalActivity;
use App\Models\CrewMember;
use App\Models\Harvest;
use App\Models\PlotPlanting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Feature\Viticulturist\PhytosanitaryProducts\Concerns\HistoricalForeignProductScenario;
use Tests\TestCase;

class HarvestEditWritePermissionTest extends TestCase
{
    use HistoricalForeignProductScenario, RefreshDatabase;

    private int $crewMembersBefore = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 5, 20)->setTime(10, 0));
    }

    public static function roles(): array
    {
        return ['viticulturist' => ['viticulturist'], 'producer' => ['producer']];
    }

    /** @dataProvider roles */
    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function test_update_after_the_activity_was_locked_persists_nothing(string $role): void
    {
        [$harvest, $component] = $this->openEdit($role);
        $harvest->activity->forceFill(['is_locked' => true])->save();

        $this->editAndSave($component)->assertHasNoErrors()->assertRedirect();

        $this->assertNothingPersisted();
    }

    /** @dataProvider roles */
    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function test_update_after_the_activity_changed_owner_persists_nothing(string $role): void
    {
        [$harvest, $component] = $this->openEdit($role);
        $harvest->activity->forceFill(['viticulturist_id' => $this->stranger->id])->save();

        $this->editAndSave($component)->assertForbidden();

        $this->assertNothingPersisted();
        $this->assertSame($this->stranger->id, $harvest->activity->fresh()->viticulturist_id);
    }

    /** @dataProvider roles */
    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function test_update_after_losing_the_update_permission_persists_nothing(string $role): void
    {
        [, $component] = $this->openEdit($role);
        Gate::before(fn ($user, $ability, $arguments) => $ability === 'update' && ($arguments[0] ?? null) instanceof AgriculturalActivity ? false : null);

        $this->editAndSave($component)->assertForbidden();

        $this->assertNothingPersisted();
    }

    public function test_the_guard_inside_the_transaction_rejects_a_change_that_happens_after_the_first_check(): void
    {
        [, $component] = $this->openEdit('viticulturist');
        $calls = 0;
        Gate::before(function ($user, $ability, $arguments) use (&$calls) {
            if ($ability === 'update' && ($arguments[0] ?? null) instanceof AgriculturalActivity) {
                return ++$calls >= 2 ? false : null;
            }

            return null;
        });

        $component->set('crew_member_id', $this->user('viticulturist')->id);
        $this->editAndSave($component)->assertForbidden();

        $this->assertSame(2, $calls);
        $this->assertNothingPersisted();
    }

    /** @dataProvider roles */
    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function test_a_legitimate_edit_of_an_own_activity_is_saved(string $role): void
    {
        [$harvest, $component] = $this->openEdit($role);

        $this->editAndSave($component)->assertHasNoErrors();

        $this->assertEquals(2222, Harvest::sole()->total_weight);
        $this->assertSame('Motivo de la edicion legitima', Harvest::sole()->edit_notes);
        $this->assertSame($this->owner->id, $harvest->activity->fresh()->viticulturist_id);
    }

    public function test_a_tampered_harvest_id_does_not_redirect_a_stale_write_to_a_foreign_harvest(): void
    {
        [$harvest, $component] = $this->openEdit('viticulturist');
        $foreign = $this->foreignHarvest();
        $harvest->activity->forceFill(['is_locked' => true])->save();

        $component->set('harvest_id', $foreign->id);
        $this->editAndSave($component);

        $this->assertEquals(1000, $foreign->fresh()->total_weight);
        $this->assertNull($foreign->fresh()->edit_notes);
        $this->assertNothingPersisted($harvest->id);
    }

    private function editAndSave($component)
    {
        $this->crewMembersBefore = CrewMember::count();

        return $component->set('total_weight', 2222)->set('edit_notes', 'Motivo de la edicion legitima')->call('update');
    }

    private function assertNothingPersisted(?int $harvestId = null): void
    {
        $harvest = Harvest::findOrFail($harvestId ?? Harvest::orderBy('id')->value('id'));
        $this->assertEquals(1000, $harvest->total_weight);
        $this->assertNull($harvest->edited_at);
        $this->assertNull($harvest->edit_notes);
        $this->assertSame($this->crewMembersBefore, CrewMember::count());
    }

    private function openEdit(string $role): array
    {
        $this->scenario($role);
        $harvest = $this->createHarvestFor($this->owner, $this->plot);
        $component = Livewire::test(EditHarvest::class, ['harvest' => $harvest->id])
            ->set('workType', 'individual')->set('crew_member_id', $this->owner->id);

        return [$harvest, $component];
    }

    private function foreignHarvest(): Harvest
    {
        $owner = $this->owner;
        $plot = $this->plot;
        $this->actingAs($this->stranger);
        $campaign = \App\Models\Campaign::getOrCreateActiveForYear($this->stranger->id);
        $strangerPlot = \App\Models\Plot::factory()->forViticulturist($this->stranger)->create(['active' => true]);
        PlotPlanting::create(['plot_id' => $strangerPlot->id, 'area_planted' => 1.0, 'status' => 'active']);
        $harvest = $this->createHarvestFor($this->stranger, $strangerPlot, $campaign->id);
        $this->actingAs($owner);
        $this->plot = $plot;

        return $harvest;
    }

    private function createHarvestFor($user, $plot, ?int $campaignId = null): Harvest
    {
        $this->actingAs($user);
        $planting = PlotPlanting::where('plot_id', $plot->id)->sole();

        Livewire::test(CreateHarvest::class)
            ->set('plot_id', (string) $plot->id)->set('plot_planting_id', $planting->id)
            ->set('activity_date', '2026-05-20')->set('harvest_start_date', '2026-05-20')
            ->set('total_weight', 1000)->set('destination_type', 'self_consumption')
            ->set('workType', 'individual')->set('crew_member_id', $user->id)
            ->call('save')->assertHasNoErrors();

        $this->actingAs($this->owner);

        return Harvest::whereHas('activity', fn ($q) => $q->where('viticulturist_id', $user->id))->with('activity')->latest('id')->firstOrFail();
    }
}
