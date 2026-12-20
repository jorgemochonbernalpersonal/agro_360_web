<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Users\Approvals;
use App\Livewire\Admin\Users\Duplicates;
use App\Livewire\Admin\Users\Index;
use App\Models\Client;
use App\Models\User;
use App\Services\Admin\UserDeactivationGuard;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminDeletionPolicyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin');
    }

    public function test_reject_refuses_to_delete_another_admin(): void
    {
        $other = $this->makeUser('admin', false);

        $this->callExpectingNotFound(fn () => Livewire::actingAs($this->admin)->test(Approvals::class)->call('reject', $other->id));

        $this->assertNotNull(User::find($other->id));
    }

    public function test_reject_refuses_to_delete_the_acting_admin(): void
    {
        $this->callExpectingNotFound(fn () => Livewire::actingAs($this->admin)->test(Approvals::class)->call('reject', $this->admin->id));

        $this->assertNotNull(User::find($this->admin->id));
    }

    public function test_reject_refuses_to_delete_an_active_regular_user(): void
    {
        $active = $this->makeUser('viticulturist');

        $this->callExpectingNotFound(fn () => Livewire::actingAs($this->admin)->test(Approvals::class)->call('reject', $active->id));

        $this->assertNotNull(User::find($active->id));
    }

    public function test_reject_still_deletes_a_pending_regular_user(): void
    {
        $pending = $this->makeUser('viticulturist', false);

        Livewire::actingAs($this->admin)->test(Approvals::class)->call('reject', $pending->id);

        $this->assertNull(User::find($pending->id));
    }

    public function test_approve_refuses_to_touch_an_admin_or_an_active_user(): void
    {
        $other = $this->makeUser('admin', false);

        $this->callExpectingNotFound(fn () => Livewire::actingAs($this->admin)->test(Approvals::class)->call('approve', $other->id));

        $this->assertFalse((bool) $other->fresh()->can_login);
    }

    public function test_approve_still_activates_a_pending_regular_user(): void
    {
        $pending = $this->makeUser('viticulturist', false);

        Livewire::actingAs($this->admin)->test(Approvals::class)->call('approve', $pending->id);

        $this->assertTrue((bool) $pending->fresh()->can_login);
    }

    public function test_read_only_admin_cannot_reject(): void
    {
        $readOnly = $this->makeUser('admin');
        $readOnly->forceFill(['is_readonly_admin' => true])->save();
        $pending = $this->makeUser('viticulturist', false);

        Livewire::actingAs($readOnly)->test(Approvals::class)->call('reject', $pending->id);

        $this->assertNotNull(User::find($pending->id));
    }

    public static function mergeModes(): array
    {
        return [
            'same account' => [false],
            'two regular users' => [true],
        ];
    }

    #[DataProvider('mergeModes')]
    public function test_account_merge_is_suspended_and_changes_nothing(bool $distinct): void
    {
        $keep = $this->makeUser('viticulturist');
        $drop = $distinct ? $this->makeUser('viticulturist') : $keep;
        $client = Client::factory()->create(['user_id' => $drop->id]);

        Livewire::actingAs($this->admin)->test(Duplicates::class)
            ->call('merge', $keep->id, $drop->id)
            ->assertDispatched('toast');

        $this->assertNotNull(User::find($drop->id));
        $this->assertSame($drop->id, $client->fresh()->user_id);
    }

    public function test_duplicates_page_still_lists_duplicates_and_offers_no_merge(): void
    {
        $first = $this->makeUser('viticulturist');
        $second = $this->makeUser('viticulturist');
        User::whereIn('id', [$first->id, $second->id])->update(['name' => 'Nombre Repetido']);

        Livewire::actingAs($this->admin)->test(Duplicates::class)
            ->set('mode', 'name')
            ->assertSee('Nombre Repetido')
            ->assertSee('La fusión de cuentas está deshabilitada temporalmente')
            ->assertDontSeeHtml('wire:click="merge');
    }

    public function test_users_index_refuses_to_delete_admins_and_self(): void
    {
        $other = $this->makeUser('admin');

        $component = Livewire::actingAs($this->admin)->test(Index::class);
        $component->call('confirmDeleteUser', $other->id)->assertSet('showDeleteModal', false);
        $component->call('confirmDeleteUser', $this->admin->id)->assertSet('showDeleteModal', false);

        $component->set('deleteUserId', $other->id)->call('deleteUser');
        $component->set('deleteUserId', $this->admin->id)->call('deleteUser');

        $this->assertNotNull(User::find($other->id));
        $this->assertNotNull(User::find($this->admin->id));
    }

    public function test_users_index_still_deletes_a_regular_user(): void
    {
        $user = $this->makeUser('viticulturist');

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('confirmDeleteUser', $user->id)
            ->call('deleteUser');

        $this->assertNull(User::find($user->id));
    }

    public function test_guard_delete_reasons(): void
    {
        $guard = app(UserDeactivationGuard::class);
        $regular = $this->makeUser('viticulturist');
        $otherAdmin = $this->makeUser('admin');

        $this->assertNull($guard->deleteBlockReason($this->admin, $regular));
        $this->assertSame('No puedes eliminar a un administrador.', $guard->deleteBlockReason($this->admin, $otherAdmin));
        $this->assertSame('No puedes eliminarte a ti mismo.', $guard->deleteBlockReason($regular, $regular));
    }

    private function callExpectingNotFound(callable $call): void
    {
        try {
            $call();
            $this->fail('Se esperaba ModelNotFoundException.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    private function makeUser(string $role, bool $canLogin = true): User
    {
        return User::factory()->create([
            'role' => $role,
            'can_login' => $canLogin,
            'email_verified_at' => now(),
        ]);
    }
}
