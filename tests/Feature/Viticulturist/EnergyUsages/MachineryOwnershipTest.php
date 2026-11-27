<?php

namespace Tests\Feature\Viticulturist\EnergyUsages;

use App\Livewire\Viticulturist\EnergyUsages\Create;
use App\Livewire\Viticulturist\EnergyUsages\Edit;
use App\Livewire\Viticulturist\EnergyUsages\Index;
use App\Models\Campaign;
use App\Models\EnergyUsage;
use App\Models\Machinery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MachineryOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'Maquinaria reservada';

    public static function roles(): array
    {
        return ['viticultor' => ['viticulturist'], 'productor' => ['producer']];
    }

    #[DataProvider('roles')]
    public function test_create_accepts_own_inactive_empty_and_untouched(string $role): void
    {
        $actor = $this->actor($role);
        $own = $this->machinery($actor);
        $inactive = $this->machinery($actor, active: false);
        $this->actingAs($actor);

        foreach ([(string) $own->id, (string) $inactive->id, ''] as $value) {
            $this->createForm()->set('machinery_id', $value)->call('save')->assertHasNoErrors();
        }
        $this->createForm()->call('save')->assertHasNoErrors()->assertRedirect();

        $this->assertSame(
            [$own->id, $inactive->id, null, null],
            EnergyUsage::orderBy('id')->pluck('machinery_id')->all(),
        );
    }

    #[DataProvider('roles')]
    public function test_create_rejects_foreign_and_missing_machinery(string $role): void
    {
        $foreign = $this->machinery($this->actor('viticulturist'), self::SECRET);
        $this->actingAs($this->actor($role));

        foreach ([$foreign->id, 999999] as $id) {
            $this->createForm()->assertDontSee(self::SECRET)
                ->set('machinery_id', (string) $id)
                ->call('save')
                ->assertHasErrors(['machinery_id']);
        }

        $this->assertSame(0, EnergyUsage::count());
    }

    #[DataProvider('roles')]
    public function test_edit_accepts_own_inactive_and_empty(string $role): void
    {
        $actor = $this->actor($role);
        $own = $this->machinery($actor);
        $inactive = $this->machinery($actor, active: false);
        $usage = $this->usage($actor, null);
        $this->actingAs($actor);

        foreach ([(string) $own->id, (string) $inactive->id, ''] as $value) {
            $this->editForm($usage)->set('machinery_id', $value)->call('save')->assertHasNoErrors();
            $this->assertSame($value === '' ? null : (int) $value, $usage->fresh()->machinery_id);
        }
    }

    #[DataProvider('roles')]
    public function test_edit_rejects_foreign_and_missing_machinery_without_writing(string $role): void
    {
        $actor = $this->actor($role);
        $foreign = $this->machinery($this->actor('viticulturist'), self::SECRET);
        $usage = $this->usage($actor, $this->machinery($actor));
        $before = $this->row($usage);
        $this->actingAs($actor);

        foreach ([$foreign->id, 999999] as $id) {
            $this->editForm($usage)
                ->set('quantity', '77')
                ->set('machinery_id', (string) $id)
                ->call('save')
                ->assertHasErrors(['machinery_id']);
        }

        $this->assertEquals($before, $this->row($usage));
    }

    #[DataProvider('roles')]
    public function test_zero_is_not_an_empty_selection_in_either_form(string $role): void
    {
        $actor = $this->actor($role);
        $usage = $this->usage($actor, $this->machinery($actor));
        $before = $this->row($usage);
        $this->actingAs($actor);

        foreach ([$this->createForm(), $this->editForm($usage)->set('quantity', '77')] as $form) {
            $form->set('machinery_id', '0')->call('save')->assertHasErrors(['machinery_id']);
        }

        $this->assertSame(1, EnergyUsage::count());
        $this->assertEquals($before, $this->row($usage));
    }

    public function test_machinery_that_changes_owner_before_saving_is_rejected(): void
    {
        $actor = $this->actor('viticulturist');
        $machinery = $this->machinery($actor);
        $this->actingAs($actor);
        $form = $this->createForm()->set('machinery_id', (string) $machinery->id);

        $machinery->update(['viticulturist_id' => $this->actor('viticulturist')->id]);

        $form->call('save')->assertHasErrors(['machinery_id']);
        $this->assertSame(0, EnergyUsage::count());
    }

    public function test_create_snapshot_reused_by_another_user_cannot_use_the_machinery(): void
    {
        $author = $this->actor('viticulturist');
        $this->actingAs($author);
        $form = $this->createForm()->set('machinery_id', (string) $this->machinery($author)->id);

        $this->actingAs($this->actor('viticulturist'));

        $form->call('save')->assertHasErrors(['machinery_id']);
        $this->assertSame(0, EnergyUsage::count());
    }

    public function test_create_action_rechecks_the_role(): void
    {
        $this->actingAs($this->actor('viticulturist'));
        $form = $this->createForm()->set('campaign_id', '');

        $this->actingAs($this->actor('winery'));

        $form->call('save')->assertForbidden();
        $this->assertSame(0, EnergyUsage::count());
    }

    public function test_edit_snapshot_reused_by_another_user_is_forbidden(): void
    {
        $author = $this->actor('viticulturist');
        $usage = $this->usage($author, null);
        $before = $this->row($usage);
        $this->actingAs($author);
        $form = $this->editForm($usage);
        $intruder = $this->actor('viticulturist');
        $own = $this->machinery($intruder);

        $this->actingAs($intruder);

        $form->set('machinery_id', (string) $own->id)->call('save')->assertForbidden();
        $this->assertEquals($before, $this->row($usage));
    }

    public function test_edit_action_rechecks_the_current_record_owner(): void
    {
        $actor = $this->actor('viticulturist');
        $usage = $this->usage($actor, null);
        $this->actingAs($actor);
        $form = $this->editForm($usage)->set('quantity', '77');

        $usage->update(['viticulturist_id' => $this->actor('viticulturist')->id]);
        $before = $this->row($usage);

        $form->call('save')->assertForbidden();
        $this->assertEquals($before, $this->row($usage));
    }

    public function test_edit_action_rechecks_the_role(): void
    {
        $actor = $this->actor('viticulturist');
        $usage = $this->usage($actor, null);
        $before = $this->row($usage);
        $this->actingAs($actor);
        $form = $this->editForm($usage)->set('quantity', '77');

        $actor->forceFill(['role' => 'winery'])->save();

        $form->call('save')->assertForbidden();
        $this->assertEquals($before, $this->row($usage));
    }

    #[DataProvider('roles')]
    public function test_historical_foreign_reference_is_neither_shown_nor_reassigned(string $role): void
    {
        $actor = $this->actor($role);
        $foreign = $this->machinery($this->actor('viticulturist'), self::SECRET);
        $usage = $this->usage($actor, $foreign);
        $before = $this->row($usage);
        $this->actingAs($actor);

        $this->get(route("{$role}.energy-usages.index"))->assertOk()->assertDontSee(self::SECRET);
        $this->get(route("{$role}.energy-usages.edit", $usage))->assertOk()->assertDontSee(self::SECRET);
        Livewire::test(Index::class)->assertDontSee(self::SECRET);
        $this->editForm($usage)->assertDontSee(self::SECRET)->call('save')->assertHasErrors(['machinery_id']);

        $this->assertEquals($before, $this->row($usage));
        $this->assertSame(self::SECRET, $foreign->fresh()->name);
    }

    public function test_foreign_record_and_other_role_are_blocked_on_entry(): void
    {
        $usage = $this->usage($this->actor('viticulturist'), null);

        $this->actingAs($this->actor('viticulturist'))
            ->get(route('viticulturist.energy-usages.edit', $usage))->assertForbidden();
        $this->actingAs($this->actor('winery'))
            ->get(route('viticulturist.energy-usages.create'))->assertForbidden();
    }

    private function createForm(): Testable
    {
        return Livewire::test(Create::class)->set('quantity', '10');
    }

    private function editForm(EnergyUsage $usage): Testable
    {
        return Livewire::test(Edit::class, ['energyUsage' => $usage]);
    }

    private function actor(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'can_login' => true,
            'is_beta_user' => true,
            'beta_ends_at' => now()->addYear(),
            'beta_access_granted' => true,
        ]);
    }

    private function machinery(User $owner, string $name = 'Tractor', bool $active = true): Machinery
    {
        return Machinery::create(['name' => $name, 'type' => 'tractor', 'viticulturist_id' => $owner->id, 'active' => $active]);
    }

    private function usage(User $owner, ?Machinery $machinery): EnergyUsage
    {
        $campaign = Campaign::getOrCreateActiveForYear($owner->id);

        return EnergyUsage::create([
            'campaign_id' => $campaign->id,
            'viticulturist_id' => $owner->id,
            'machinery_id' => $machinery?->id,
            'date' => '2026-05-01',
            'energy_type' => 'diesel',
            'unit' => 'liters',
            'quantity' => 10,
            'active' => true,
        ]);
    }

    private function row(EnergyUsage $usage): object
    {
        return DB::table('energy_usages')->find($usage->id);
    }
}
