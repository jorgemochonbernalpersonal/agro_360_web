<?php

namespace Tests\Feature\Api\Winery;

use App\Models\Campaign;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PUT /api/v1/winery/campaigns/{id} opera sobre las campañas de los viticultores VINCULADOS a la bodega (con acceso
 * al cuaderno), no sobre las campañas propias del módulo Livewire de Bodega. Una campaña con locked_at es inmutable:
 * el rechazo reutiliza el contrato de destroy (422 con solo `message`), que la app móvil ya sabe mostrar.
 */
class WineryCampaignLockedUpdateTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/winery/campaigns';

    private const LOCKED_MESSAGE = 'No se puede modificar una campaña bloqueada.';

    private User $winery;

    private User $viticulturist;

    protected function setUp(): void
    {
        parent::setUp();

        $this->winery = User::factory()->winery()->create(['can_login' => true]);
        $this->viticulturist = User::factory()->viticulturist()->create(['can_login' => false]);
        $this->link($this->winery, $this->viticulturist, true);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function apiRoles(): array
    {
        return ['bodega' => ['winery'], 'productor' => ['producer']];
    }

    // ── Campaña bloqueada: rechazo sin efectos ───────────────────────────────

    #[DataProvider('apiRoles')]
    public function test_update_of_a_locked_campaign_is_rejected_and_changes_nothing(string $role): void
    {
        $owner = $this->wineryOfRole($role);
        $campaign = $this->campaign(2019, true, true);
        $other = User::factory()->viticulturist()->create(['can_login' => false]);
        $before = $this->tableState();

        $this->api($owner)->putJson(self::URL."/{$campaign->id}", [
            'name' => 'Editada tras la firma',
            'year' => 2020,
            'start_date' => '2020-08-01',
            'end_date' => '2020-11-30',
            'description' => 'Texto nuevo',
            'active' => false,
            'locked_at' => null,
            'final_validation_signed' => false,
            'mid_validation_signed' => false,
            'viticulturist_id' => $other->id,
        ])->assertStatus(422)->assertExactJson(['message' => self::LOCKED_MESSAGE]);

        $this->assertSame($before, $this->tableState());
        $this->assertNotNull($campaign->fresh()->locked_at);
        $this->assertSame($this->viticulturist->id, $campaign->fresh()->viticulturist_id);
    }

    public function test_update_and_destroy_reject_a_locked_campaign_with_the_same_contract(): void
    {
        $campaign = $this->campaign(2019, false, true);
        $before = $this->tableState();

        $this->api($this->winery);
        $update = $this->putJson(self::URL."/{$campaign->id}", ['name' => 'Editada']);
        $destroy = $this->deleteJson(self::URL."/{$campaign->id}");

        $update->assertStatus(422);
        $destroy->assertStatus(422)->assertExactJson(['message' => 'No se puede eliminar una campaña bloqueada.']);
        $this->assertSame(array_keys($destroy->json()), array_keys($update->json()));
        $this->assertSame($before, $this->tableState());
    }

    // ── Cierre posterior y concurrencia ──────────────────────────────────────

    public function test_a_campaign_closed_by_its_viticulturist_after_an_edit_rejects_the_next_one(): void
    {
        $this->viticulturist->update(['can_login' => true]);
        $campaign = $this->campaign(2019, true);

        $this->api($this->winery)->putJson(self::URL."/{$campaign->id}", ['name' => 'Antes del cierre'])->assertOk();

        $this->api($this->viticulturist)->postJson("/api/v1/viticulturist/campaigns/{$campaign->id}/lock")->assertOk();
        $afterClosing = $this->tableState();

        $this->api($this->winery)->putJson(self::URL."/{$campaign->id}", ['name' => 'Después del cierre', 'active' => true])
            ->assertStatus(422)->assertExactJson(['message' => self::LOCKED_MESSAGE]);

        $this->assertSame($afterClosing, $this->tableState());
        $this->assertSame('Antes del cierre', $campaign->fresh()->name);
        $this->assertFalse($campaign->fresh()->active);
    }

    public function test_the_lock_check_and_the_write_run_in_one_transaction_that_locks_the_row(): void
    {
        $campaign = $this->campaign(2019);
        $baseline = DB::transactionLevel();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            if (str_contains($query->sql, '`campaigns`')) {
                $statements[] = ['sql' => $query->sql, 'level' => DB::transactionLevel()];
            }
        });

        $this->api($this->winery)->putJson(self::URL."/{$campaign->id}", ['name' => 'Renombrada'])->assertOk();

        $locking = array_filter($statements, fn (array $s) => str_contains($s['sql'], 'for update'));
        $writes = array_filter($statements, fn (array $s) => str_starts_with($s['sql'], 'update '));
        $this->assertCount(1, $locking, 'La fila de la campaña debe leerse con bloqueo (for update).');
        $this->assertCount(1, $writes);
        foreach ([...$locking, ...$writes] as $statement) {
            $this->assertGreaterThan($baseline, $statement['level'], 'Debe ejecutarse dentro de la transacción de la acción.');
        }
    }

    // ── Campaña sin bloquear: sin cambios de comportamiento ──────────────────

    #[DataProvider('apiRoles')]
    public function test_a_linked_winery_still_updates_an_unlocked_campaign(string $role): void
    {
        $owner = $this->wineryOfRole($role);
        $campaign = $this->campaign(2019, true);

        $this->api($owner)->putJson(self::URL."/{$campaign->id}", [
            'name' => 'Renombrada', 'year' => 2020, 'start_date' => '2020-08-01', 'end_date' => '2020-11-30',
            'description' => 'Nueva', 'active' => false,
        ])->assertOk()->assertExactJson(['data' => [
            'id' => $campaign->id,
            'name' => 'Renombrada',
            'year' => 2020,
            'viticulturist_id' => $this->viticulturist->id,
            'viticulturist_name' => $this->viticulturist->name,
            'start_date' => '2020-08-01',
            'end_date' => '2020-11-30',
            'active' => false,
            'description' => 'Nueva',
            'mid_validation_signed' => false,
            'final_validation_signed' => false,
            'locked_at' => null,
            'created_at' => $campaign->fresh()->created_at->toIso8601String(),
        ]]);

        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id, 'name' => 'Renombrada', 'year' => 2020, 'active' => false]);
    }

    public function test_an_unlocked_campaign_keeps_validating_its_payload(): void
    {
        $campaign = $this->campaign(2019);
        $before = $this->tableState();

        $this->api($this->winery)->putJson(self::URL."/{$campaign->id}", ['year' => 1999])
            ->assertStatus(422)->assertJsonValidationErrors(['year']);

        $this->assertSame($before, $this->tableState());
    }

    // ── Vinculación, acceso al cuaderno y rol: siguen igual ──────────────────

    public function test_a_locked_campaign_of_an_unlinked_viticulturist_is_not_found_not_rejected(): void
    {
        $campaign = $this->campaign(2019, false, true);
        $stranger = User::factory()->winery()->create(['can_login' => true]);
        $before = $this->tableState();

        $this->api($stranger)->putJson(self::URL."/{$campaign->id}", ['name' => 'Ajena'])->assertNotFound();

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_locked_campaign_without_notebook_access_is_not_found_not_rejected(): void
    {
        $revoked = User::factory()->viticulturist()->create(['can_login' => false]);
        $this->link($this->winery, $revoked, false);
        $campaign = Campaign::factory()->forViticulturist($revoked)->create(['year' => 2018, 'locked_at' => now()]);
        $before = $this->tableState();

        $this->api($this->winery)->putJson(self::URL."/{$campaign->id}", ['name' => 'Sin acceso'])->assertNotFound();

        $this->assertSame($before, $this->tableState());
    }

    public function test_the_wineries_own_campaigns_are_not_reachable_through_this_endpoint(): void
    {
        $own = Campaign::factory()->forViticulturist($this->winery)->create(['year' => 2019, 'locked_at' => now()]);
        $before = $this->tableState();

        $this->api($this->winery)->putJson(self::URL."/{$own->id}", ['name' => 'Propia'])->assertNotFound();

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_missing_campaign_is_not_found_before_its_payload_is_validated(): void
    {
        $this->api($this->winery)->putJson(self::URL.'/999999', ['year' => 1999])->assertNotFound();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function deniedRoles(): array
    {
        return ['viticultor' => ['viticulturist'], 'supervisor' => ['supervisor'], 'administrador' => ['admin']];
    }

    #[DataProvider('deniedRoles')]
    public function test_roles_outside_winery_and_producer_are_forbidden_on_a_locked_campaign(string $role): void
    {
        $campaign = $this->campaign(2019, false, true);
        $intruder = User::factory()->create(['role' => $role, 'can_login' => true]);
        $this->link($this->winery, $intruder, true);
        $before = $this->tableState();

        $this->api($intruder)->putJson(self::URL."/{$campaign->id}", ['name' => 'Intruso'])->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_guest_cannot_update_a_locked_campaign(): void
    {
        $campaign = $this->campaign(2019, false, true);
        $before = $this->tableState();

        $this->putJson(self::URL."/{$campaign->id}", ['name' => 'Anónima'])->assertUnauthorized();

        $this->assertSame($before, $this->tableState());
    }

    // ── Utilidades ───────────────────────────────────────────────────────────

    private function wineryOfRole(string $role): User
    {
        if ($role === 'winery') {
            return $this->winery;
        }

        $producer = User::factory()->producer()->create(['can_login' => true]);
        $this->link($producer, $this->viticulturist, true);

        return $producer;
    }

    private function link(User $winery, User $viticulturist, bool $notebookAccess): void
    {
        WineryViticulturist::create([
            'winery_id' => $winery->id,
            'viticulturist_id' => $viticulturist->id,
            'source' => WineryViticulturist::SOURCE_OWN,
            'notebook_access' => $notebookAccess,
        ]);
    }

    private function campaign(int $year, bool $active = false, bool $locked = false): Campaign
    {
        $signed = $locked ? [
            'mid_validation_signed' => true,
            'mid_validation_date' => now()->subDays(40),
            'mid_validation_user_id' => $this->viticulturist->id,
            'final_validation_signed' => true,
            'final_validation_date' => now()->subDays(30),
            'final_validation_user_id' => $this->viticulturist->id,
            'locked_at' => now()->subDays(30),
        ] : [];

        return Campaign::factory()->forViticulturist($this->viticulturist)->create($signed + [
            'name' => "Vendimia {$year}", 'year' => $year, 'active' => $active, 'locked_at' => null,
        ]);
    }

    private function api(User $user): self
    {
        Sanctum::actingAs($user, ['*']);

        return $this;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tableState(): array
    {
        return DB::table('campaigns')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }
}
