<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Users\Approvals;
use App\Livewire\Admin\Users\Index;
use App\Livewire\Admin\Users\Show;
use App\Models\Campaign;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Plot;
use App\Models\SoilType;
use App\Models\User;
use App\Models\WineryViticulturist;
use App\Services\Accounts\AccountDeletionService;
use App\Services\Accounts\AccountRetentionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

class AccountRetentionTest extends TestCase
{
    use RefreshDatabase;

    private const ECONOMIC = 'Esta cuenta conserva documentación económica. No se puede eliminar; desactívala en su lugar.';

    private const ACTIVITY = 'Esta cuenta tiene actividad o datos de negocio que deben conservarse. No se puede eliminar; desactívala en su lugar.';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin');
    }

    public static function emptyRoles(): array
    {
        return [
            'viticulturist' => ['viticulturist'],
            'winery' => ['winery'],
            'producer' => ['producer'],
            'supervisor' => ['supervisor'],
        ];
    }

    #[DataProvider('emptyRoles')]
    public function test_an_account_without_activity_can_still_be_deleted(string $role): void
    {
        $user = $this->makeUser($role);

        $this->assertNull($this->service()->delete($user));

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('campaigns', ['viticulturist_id' => $user->id]);
    }

    public function test_links_and_settings_alone_do_not_retain_an_account(): void
    {
        $winery = $this->makeUser('winery');
        $ghost = $this->makeUser('viticulturist', false);
        WineryViticulturist::create([
            'winery_id' => $winery->id,
            'viticulturist_id' => $ghost->id,
            'source' => 'own',
            'assigned_by' => $winery->id,
        ]);
        $this->insertInvoicingSettings($ghost, 1);

        $this->assertNull($this->service()->delete($ghost));

        $this->assertDatabaseMissing('users', ['id' => $ghost->id]);
        $this->assertDatabaseHas('users', ['id' => $winery->id]);
    }

    public static function requestParties(): array
    {
        return [
            'requesting winery' => ['winery'],
            'requested grower' => ['viticulturist'],
        ];
    }

    #[DataProvider('requestParties')]
    public function test_a_pending_notebook_request_does_not_retain_an_empty_account(string $party): void
    {
        $accounts = [
            'winery' => $this->makeUser('winery'),
            'viticulturist' => $this->makeUser('viticulturist', false),
        ];
        DB::table('notebook_access_requests')->insert([
            'winery_id' => $accounts['winery']->id,
            'viticulturist_id' => $accounts['viticulturist']->id,
            'requested_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertNull($this->service()->delete($accounts[$party]));
        $this->assertDatabaseMissing('users', ['id' => $accounts[$party]->id]);
    }

    public function test_an_account_holding_invoice_numbering_keeps_its_series(): void
    {
        $winery = $this->makeUser('winery');
        DB::table('document_series')->insert([
            'user_id' => $winery->id,
            'series' => 'F',
            'year' => 2026,
            'last_number' => 7,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(self::ECONOMIC, $this->service()->delete($winery));

        $this->assertDatabaseHas('users', ['id' => $winery->id]);
        $this->assertDatabaseHas('document_series', ['user_id' => $winery->id, 'last_number' => 7]);
    }

    public function test_every_classified_reference_exists_in_the_schema(): void
    {
        $constants = (new ReflectionClass(AccountRetentionPolicy::class))->getConstants();

        $unknown = array_filter(
            array_merge($constants['DISPOSABLE_REFERENCES'], $constants['KEPT_REFERENCES_NULLED_ON_DELETE']),
            fn (string $reference) => ! Schema::hasColumn(...explode('.', $reference)),
        );

        $this->assertSame([], array_values($unknown));
    }

    public function test_a_failed_deletion_keeps_the_account_and_its_campaign(): void
    {
        $user = $this->makeUser('viticulturist');
        User::deleting(function (): never {
            throw new RuntimeException('fallo simulado');
        });

        try {
            $this->service()->delete($user);
            $this->fail('Se esperaba RuntimeException.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('users', ['id' => $user->id]);
            $this->assertDatabaseHas('campaigns', ['viticulturist_id' => $user->id]);
        }
    }

    public function test_an_admin_account_is_never_deleted(): void
    {
        $other = $this->makeUser('admin');

        $this->assertSame('No puedes eliminar a un administrador.', $this->service()->delete($other));

        $this->assertDatabaseHas('users', ['id' => $other->id]);
    }

    public static function retainedData(): array
    {
        return [
            'issued invoice' => ['invoice', self::ECONOMIC],
            'subscription payment' => ['payment', self::ECONOMIC],
            'advanced numbering counter' => ['counter', self::ECONOMIC],
            'invoice of another account that names it' => ['invoiceOfAnother', self::ECONOMIC],
            'sale number issued on the account' => ['saleSequence', self::ECONOMIC],
            'plot' => ['plot', self::ACTIVITY],
            'signature on another campaign' => ['signature', self::ACTIVITY],
            'client' => ['client', self::ACTIVITY],
            'custom catalog entry' => ['catalog', self::ACTIVITY],
            'locked campaign' => ['lockedCampaign', self::ACTIVITY],
            'campaign with data' => ['usedCampaign', self::ACTIVITY],
        ];
    }

    #[DataProvider('retainedData')]
    public function test_an_account_with_data_to_keep_survives_with_its_data(string $kind, string $message): void
    {
        $user = $this->makeUser('viticulturist', false);
        $this->give($user, $kind);
        $before = $this->footprint($user);

        $this->assertSame($message, $this->service()->delete($user));

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertSame($before, $this->footprint($user));
    }

    public function test_users_list_explains_why_and_keeps_the_account(): void
    {
        $user = $this->makeUser('viticulturist');
        $this->give($user, 'invoice');

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('confirmDeleteUser', $user->id)
            ->assertSee(self::ECONOMIC)
            ->assertDontSee('Eliminar definitivamente')
            ->call('deleteUser');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('security_events', ['event' => 'user_deleted_by_admin']);
    }

    public function test_user_detail_explains_why_and_keeps_the_account(): void
    {
        $user = $this->makeUser('viticulturist');
        $this->give($user, 'plot');

        Livewire::actingAs($this->admin)->test(Show::class, ['user' => $user])
            ->call('confirmDeleteUser')
            ->assertSee(self::ACTIVITY)
            ->assertDontSee('Eliminar definitivamente')
            ->call('deleteUser')
            ->assertNoRedirect();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_rejecting_a_pending_account_with_data_keeps_it(): void
    {
        $pending = $this->makeUser('viticulturist', false);
        $this->give($pending, 'client');

        Livewire::actingAs($this->admin)->test(Approvals::class)->call('reject', $pending->id);

        $this->assertDatabaseHas('users', ['id' => $pending->id]);
        $this->assertDatabaseMissing('security_events', ['event' => 'user_rejected_by_admin']);
    }

    public static function unverifiedCommands(): array
    {
        return [
            'scheduled' => ['users:delete-unverified'],
            'manual' => ['users:cleanup-unverified'],
        ];
    }

    #[DataProvider('unverifiedCommands')]
    public function test_unverified_cleanup_keeps_accounts_with_data_and_inactive_accounts(string $command): void
    {
        $withData = $this->makeStaleUser(true);
        $this->give($withData, 'plot');
        $inactive = $this->makeStaleUser(false);
        $empty = $this->makeStaleUser(true);

        $this->assertSame(0, Artisan::call($command, ['--hours' => 24, '--no-interaction' => true]));

        $this->assertDatabaseHas('users', ['id' => $withData->id]);
        $this->assertDatabaseHas('plots', ['viticulturist_id' => $withData->id]);
        $this->assertDatabaseHas('users', ['id' => $inactive->id]);
        $this->assertDatabaseMissing('users', ['id' => $empty->id]);
    }

    public function test_ghost_purge_keeps_ghosts_with_data(): void
    {
        $withData = $this->makeGhost();
        $this->give($withData, 'plot');
        $empty = $this->makeGhost();

        $this->artisan('viticulturists:purge-abandoned-ghosts')
            ->expectsConfirmation('¿Eliminar 1 viticultor(es) ghost sin datos? (Se eliminan también sus relaciones winery_viticulturist via CASCADE)', 'yes')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $withData->id]);
        $this->assertDatabaseMissing('users', ['id' => $empty->id]);
    }

    private function service(): AccountDeletionService
    {
        return app(AccountDeletionService::class);
    }

    private function give(User $user, string $kind): void
    {
        match ($kind) {
            'invoice' => Invoice::factory()->create(['user_id' => $user->id, 'client_id' => Client::factory()->create(['user_id' => $user->id])->id]),
            'invoiceOfAnother' => Invoice::factory()->create(['viticulturist_id' => $user->id]),
            'payment' => DB::table('payments')->insert(['user_id' => $user->id, 'amount' => 10, 'created_at' => now(), 'updated_at' => now()]),
            'counter' => $this->insertInvoicingSettings($user, 7),
            'saleSequence' => $user->forceFill(['harvest_sale_seq' => 1])->save(),
            'signature' => Campaign::getOrCreateActiveForYear($this->makeUser('viticulturist')->id)->forceFill(['mid_validation_user_id' => $user->id])->save(),
            'plot' => Plot::factory()->create(['viticulturist_id' => $user->id]),
            'client' => Client::factory()->create(['user_id' => $user->id]),
            'catalog' => SoilType::create(['user_id' => $user->id, 'name' => 'Arcilloso propio', 'active' => true]),
            'lockedCampaign' => Campaign::getOrCreateActiveForYear($user->id)->forceFill(['locked_at' => now()])->save(),
            'usedCampaign' => DB::table('planned_works')->insert($this->plannedWork($user)),
        };
    }

    private function plannedWork(User $user): array
    {
        $other = $this->makeUser('viticulturist');

        return [
            'viticulturist_id' => $other->id,
            'campaign_id' => Campaign::getOrCreateActiveForYear($user->id)->id,
            'category' => 'poda',
            'title' => 'Trabajo previsto',
            'planned_date' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function insertInvoicingSettings(User $user, int $counter): bool
    {
        return DB::table('invoicing_settings')->insert([
            'user_id' => $user->id,
            'invoice_counter' => $counter,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function footprint(User $user): array
    {
        return array_map(
            fn (array $reference) => DB::table($reference[0])->where($reference[1], $user->id)->count(),
            [
                ['invoices', 'user_id'],
                ['invoices', 'viticulturist_id'],
                ['payments', 'user_id'],
                ['invoicing_settings', 'user_id'],
                ['plots', 'viticulturist_id'],
                ['clients', 'user_id'],
                ['soil_types', 'user_id'],
                ['campaigns', 'viticulturist_id'],
            ],
        );
    }

    private function makeStaleUser(bool $canLogin): User
    {
        return User::factory()->create([
            'role' => 'viticulturist',
            'can_login' => $canLogin,
            'email_verified_at' => null,
            'created_at' => now()->subHours(25),
        ]);
    }

    private function makeGhost(): User
    {
        return User::factory()->create([
            'role' => 'viticulturist',
            'can_login' => false,
            'invitation_token' => null,
            'invitation_sent_at' => null,
            'created_at' => now()->subDays(120),
        ]);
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
