<?php

namespace Tests\Feature\Accounts;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\User;
use App\Models\WineryViticulturist;
use App\Services\Accounts\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountSelfDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Password-Sintetica-1';

    public function test_an_empty_account_is_deleted_and_its_tokens_revoked(): void
    {
        $user = $this->account();
        $user->createToken('otro-dispositivo');

        $this->deleteAs($user)->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);
    }

    public function test_an_account_with_invoices_gets_409_and_nothing_changes(): void
    {
        $user = $this->account();
        $client = Client::factory()->create(['user_id' => $user->id]);
        Invoice::factory()->create(['user_id' => $user->id, 'client_id' => $client->id]);
        $before = (array) DB::table('users')->where('id', $user->id)->first();

        $response = $this->deleteAs($user)->assertStatus(409)
            ->assertJson(['code' => 'account_retention', 'reason' => 'economic', 'support_email' => config('app.legal_contact_email')]);

        $this->assertLessThan(300, mb_strlen($response->json('message')));
        $this->assertStringContainsString('documentación', $response->getContent());
        $this->assertStringNotContainsString('"', $response->json('message'));
        $this->assertSame($before, (array) DB::table('users')->where('id', $user->id)->first());
        $this->assertDatabaseHas('invoices', ['user_id' => $user->id]);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_an_organization_with_links_gets_409_and_the_third_party_stays(): void
    {
        $winery = $this->account(['role' => 'winery']);
        $grower = User::factory()->viticulturist()->create();
        WineryViticulturist::create([
            'winery_id' => $winery->id, 'viticulturist_id' => $grower->id,
            'source' => WineryViticulturist::SOURCE_OWN, 'assigned_by' => $winery->id,
        ]);

        $this->deleteAs($winery)->assertStatus(409)->assertJson(['reason' => 'relations']);

        $this->assertDatabaseHas('winery_viticulturist', ['winery_id' => $winery->id]);
        $this->assertNotNull(app(AccountDeletionService::class)->delete($winery));
        $this->assertDatabaseHas('users', ['id' => $winery->id]);
    }

    public function test_the_linked_grower_can_still_delete_an_empty_account(): void
    {
        $grower = $this->account(['role' => 'viticulturist']);
        WineryViticulturist::create([
            'winery_id' => User::factory()->winery()->create()->id, 'viticulturist_id' => $grower->id,
            'source' => WineryViticulturist::SOURCE_OWN, 'assigned_by' => $grower->id,
        ]);

        $this->deleteAs($grower)->assertOk();
    }

    public function test_a_wrong_password_keeps_the_account(): void
    {
        $user = $this->account();

        $this->deleteAs($user, 'incorrecta')->assertStatus(422);

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_an_administrator_gets_403(): void
    {
        $admin = $this->account(['role' => 'admin']);

        $this->deleteAs($admin)->assertStatus(403)->assertJson(['code' => 'account_admin']);

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_a_technical_failure_returns_500_and_keeps_account_and_tokens(): void
    {
        $user = $this->account();
        User::deleting(fn () => DB::statement('SELECT * FROM tabla_inexistente'));

        $this->deleteAs($user)->assertStatus(500);

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_the_public_page_does_not_promise_operations_that_do_not_exist(): void
    {
        $this->get(route('account-deletion'))->assertOk()
            ->assertSee(config('app.legal_contact_email'))
            ->assertDontSee('se eliminan automáticamente')
            ->assertDontSee('anonimizada')
            ->assertDontSee('4 años');
    }

    private function account(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'role' => 'viticulturist', 'can_login' => true, 'password' => Hash::make(self::PASSWORD),
        ]);
    }

    private function deleteAs(User $user, string $password = self::PASSWORD)
    {
        $token = $user->createToken('movil', [$user->role])->plainTextToken;

        return $this->withToken($token)->deleteJson('/api/v1/account', ['password' => $password]);
    }
}
