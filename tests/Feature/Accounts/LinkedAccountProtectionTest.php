<?php

namespace Tests\Feature\Accounts;

use App\Livewire\Viticulturist\Viticulturists\Index as ViticulturistList;
use App\Livewire\Winery\Viticulturists\Edit as WineryEdit;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class LinkedAccountProtectionTest extends TestCase
{
    use RefreshDatabase;

    private User $winery;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->winery = User::factory()->winery()->create(['can_login' => true, 'is_beta_user' => true]);
        Sanctum::actingAs($this->winery, ['winery']);
    }

    public function test_a_winery_cannot_change_the_identity_of_or_invite_a_deactivated_account(): void
    {
        $this->assertWineryCannotTouch($this->linked(function (User $account) {
            $account->deactivate();
        }, ['can_login' => true]));
    }

    public function test_a_winery_cannot_change_the_identity_of_or_invite_an_unclassified_account(): void
    {
        $this->assertWineryCannotTouch($this->linked(function (User $account) {
            DB::table('users')->where('id', $account->id)->update(['activation_pending_at' => null]);
        }));
    }

    public function test_a_winery_cannot_invite_an_active_account(): void
    {
        $account = $this->linked(null, ['can_login' => true]);

        $this->invite($account)->assertStatus(422);

        $this->assertNull($account->fresh()->invitation_token);
    }

    public function test_a_winery_still_manages_a_record_that_awaits_activation(): void
    {
        $account = $this->linked();

        $this->rename($account, 'corregido@example.com')->assertOk();
        $this->invite($account, 'corregido@example.com')->assertOk();

        $this->assertSame('corregido@example.com', $account->fresh()->email);
        $this->assertNotNull($account->fresh()->invitation_token);
    }

    public function test_changing_the_email_cancels_the_invitation_and_the_verification(): void
    {
        $account = $this->linked(null, ['email_verified_at' => now()]);
        $this->invite($account)->assertOk();

        $this->rename($account, 'corregido@example.com')->assertOk();

        $this->assertNull($account->fresh()->invitation_token);
        $this->assertNull($account->fresh()->email_verified_at);
    }

    public function test_the_web_edit_screen_leaves_a_deactivated_identity_alone(): void
    {
        $account = $this->linked(fn (User $account) => $account->deactivate(), ['can_login' => true]);
        $this->actingAs($this->winery);

        Livewire::test(WineryEdit::class, ['viticulturist' => $account])
            ->assertSet('isGhost', false)
            ->set('email', 'propio@example.com')
            ->call('save');

        $this->assertSame($account->email, $account->fresh()->email);
    }

    public function test_a_producer_can_only_delete_a_never_activated_record(): void
    {
        $producer = User::factory()->viticulturist()->create(['can_login' => true]);
        $active = $this->subordinate($producer, ['can_login' => true]);
        $deactivated = $this->subordinate($producer, ['can_login' => true]);
        $deactivated->deactivate();
        $pending = $this->subordinate($producer);
        $this->actingAs($producer);

        $list = Livewire::test(ViticulturistList::class)
            ->call('delete', $active->id)
            ->call('delete', $deactivated->id)
            ->call('delete', $pending->id);

        $this->assertDatabaseHas('users', ['id' => $active->id]);
        $this->assertDatabaseHas('users', ['id' => $deactivated->id]);
        $this->assertDatabaseMissing('users', ['id' => $pending->id]);
    }

    public function test_a_commercial_link_cannot_choose_the_email_of_a_record_without_one(): void
    {
        $account = $this->linked(null, ['email' => 'viticultores.sintetico@noemail.agro365.es']);
        WineryViticulturist::where('viticulturist_id', $account->id)->update(['source' => 'viticulturist']);

        $this->invite($account, 'propio@example.com')->assertStatus(422);

        $this->assertSame($account->email, $account->fresh()->email);
    }

    private function assertWineryCannotTouch(User $account): void
    {
        $this->rename($account, 'propio@example.com')->assertOk();
        $this->invite($account, 'propio@example.com')->assertStatus(422);

        $current = $account->fresh();
        $this->assertSame($account->email, $current->email);
        $this->assertSame($account->name, $current->name);
        $this->assertNull($current->invitation_token);
    }

    private function linked(?callable $after = null, array $attributes = []): User
    {
        $account = User::factory()->viticulturist()->create($attributes + ['can_login' => false, 'email_verified_at' => null]);
        WineryViticulturist::create([
            'winery_id' => $this->winery->id, 'viticulturist_id' => $account->id,
            'source' => WineryViticulturist::SOURCE_OWN, 'assigned_by' => $this->winery->id,
        ]);

        if ($after) {
            $after($account);
        }

        return $account->fresh();
    }

    private function subordinate(User $producer, array $attributes = []): User
    {
        $account = User::factory()->viticulturist()->create($attributes + ['can_login' => false]);
        WineryViticulturist::create([
            'winery_id' => null, 'viticulturist_id' => $account->id,
            'source' => WineryViticulturist::SOURCE_VITICULTURIST,
            'parent_viticulturist_id' => $producer->id, 'assigned_by' => $producer->id,
        ]);

        return $account->fresh();
    }

    private function rename(User $account, string $email)
    {
        return $this->putJson("/api/v1/winery/viticulturists/{$account->id}", ['name' => 'Otro Nombre', 'email' => $email]);
    }

    private function invite(User $account, ?string $email = null)
    {
        return $this->postJson("/api/v1/winery/viticulturists/{$account->id}/invite", ['email' => $email ?? $account->email]);
    }
}
