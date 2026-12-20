<?php

namespace Tests\Feature\Accounts;

use App\Livewire\Admin\Users\Index;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class AccountStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_account_created_without_access_awaits_activation(): void
    {
        $account = User::factory()->viticulturist()->create(['can_login' => false]);

        $this->assertTrue($account->fresh()->awaitsActivation());
    }

    public function test_deactivating_marks_the_account_and_drops_its_invitation(): void
    {
        $account = User::factory()->viticulturist()->create(['can_login' => true, 'invitation_token' => 'abc']);

        $account->update(['can_login' => false]);

        $account->refresh();
        $this->assertNotNull($account->deactivated_at);
        $this->assertNull($account->activation_pending_at);
        $this->assertNull($account->invitation_token);
        $this->assertFalse($account->awaitsActivation());
    }

    public function test_reactivating_clears_the_marks(): void
    {
        $account = User::factory()->viticulturist()->create(['can_login' => true]);
        $account->deactivate();

        $account->update(['can_login' => true]);

        $this->assertNull($account->fresh()->deactivated_at);
    }

    public function test_the_admin_api_deactivation_of_a_pending_account_blocks_its_activation(): void
    {
        $account = User::factory()->viticulturist()->create(['can_login' => false]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'can_login' => true]), ['admin']);

        $this->postJson("/api/v1/admin/users/{$account->id}/deactivate")->assertOk();

        $this->assertNotNull($account->fresh()->deactivated_at);
        $this->assertFalse($account->fresh()->awaitsActivation());
    }

    public function test_the_admin_bulk_actions_keep_the_marks_consistent(): void
    {
        $account = User::factory()->viticulturist()->create(['can_login' => true]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'can_login' => true]));
        $list = Livewire::test(Index::class);

        $list->set('selectedUsers', [$account->id])->call('bulkDeactivate');
        $this->assertNotNull($account->fresh()->deactivated_at);

        $list->set('selectedUsers', [$account->id])->call('bulkActivate');
        $this->assertNull($account->fresh()->deactivated_at);
    }

    public function test_the_migration_leaves_historical_accounts_restricted(): void
    {
        $migration = require database_path('migrations/2026_12_19_000001_add_account_access_marks_to_users_table.php');
        $account = User::factory()->viticulturist()->create(['can_login' => false]);

        $migration->down();
        $migration->up();

        $account->refresh();
        $this->assertFalse($account->can_login);
        $this->assertNull($account->activation_pending_at);
        $this->assertNull($account->deactivated_at);
        $this->assertFalse($account->awaitsActivation());
    }

    public function test_the_review_command_only_lists_until_it_is_told_to_apply(): void
    {
        $account = $this->historicalGhost();

        $this->artisan('accounts:classify-pending-activation')->assertSuccessful();
        $this->assertNull($account->fresh()->activation_pending_at);

        $this->artisan('accounts:classify-pending-activation', ['--apply' => true])->assertSuccessful();
        $this->assertTrue($account->fresh()->awaitsActivation());
    }

    public function test_the_review_command_skips_accounts_that_show_any_past_access(): void
    {
        $accounts = [
            'logged in' => $this->historicalGhost(['last_login_at' => now()]),
            'verified' => $this->historicalGhost(['email_verified_at' => now()]),
            'activated' => $this->historicalGhost(['activated_at' => now()]),
            'temporary password' => $this->historicalGhost(['password_must_reset' => true]),
            'google' => $this->historicalGhost(['google_id' => 'g-1']),
            'nobody created it' => $this->historicalGhost([], false),
            'administrative event' => $this->historicalGhost(),
        ];
        DB::table('security_events')->insert([
            'level' => 'info', 'event' => 'users_bulk_deactivated', 'message' => 'x',
            'context' => json_encode(['user_ids' => [$accounts['administrative event']->id]]),
        ]);

        $this->artisan('accounts:classify-pending-activation', ['--apply' => true])->assertSuccessful();

        foreach ($accounts as $why => $account) {
            $this->assertNull($account->fresh()->activation_pending_at, $why);
        }
    }

    public function test_the_ghost_purge_keeps_deactivated_and_unclassified_accounts(): void
    {
        $pending = User::factory()->viticulturist()->create(['can_login' => false, 'created_at' => now()->subDays(200)]);
        $deactivated = User::factory()->viticulturist()->create(['can_login' => true, 'created_at' => now()->subDays(200)]);
        $deactivated->deactivate();
        $unclassified = $this->historicalGhost(['created_at' => now()->subDays(200)]);

        $this->artisan('viticulturists:purge-abandoned-ghosts')
            ->expectsConfirmation('¿Eliminar 1 viticultor(es) ghost sin datos? (Se eliminan también sus relaciones winery_viticulturist via CASCADE)', 'yes')
            ->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $pending->id]);
        $this->assertDatabaseHas('users', ['id' => $deactivated->id]);
        $this->assertDatabaseHas('users', ['id' => $unclassified->id]);
    }

    private function historicalGhost(array $attributes = [], bool $createdByWinery = true): User
    {
        $account = User::factory()->viticulturist()->create(['can_login' => false, 'email_verified_at' => null]);
        DB::table('users')->where('id', $account->id)->update($attributes + ['activation_pending_at' => null]);

        if ($createdByWinery) {
            $winery = User::factory()->winery()->create();
            WineryViticulturist::create([
                'winery_id' => $winery->id, 'viticulturist_id' => $account->id,
                'source' => WineryViticulturist::SOURCE_OWN, 'assigned_by' => $winery->id,
            ]);
        }

        return $account->fresh();
    }
}
