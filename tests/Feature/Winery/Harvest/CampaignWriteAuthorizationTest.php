<?php

namespace Tests\Feature\Winery\Harvest;

use App\Livewire\Winery\Harvest\Campaigns\Edit;
use App\Livewire\Winery\Harvest\Campaigns\Index;
use App\Models\Campaign;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * SEG-CAMPAÑAS-2: la autorización de las campañas de vendimia se aplica cuando se ejecuta la acción, no solo al abrir
 * la página. Ni el middleware de rol de la ruta ni mount() vuelven a ejecutarse en /livewire/update, y un snapshot de
 * Livewire está firmado pero no ligado a un usuario: quien lo reutiliza llega a save(), delete() o toggleActive().
 *
 * Contrato (rol + propiedad + bloqueo, sin plan: decisión A):
 * - Crear, editar, borrar y activar/desactivar: Bodega y Productor (con o sin plan), como las rutas.
 * - Editar, borrar y activar/desactivar: solo el propietario y mientras la campaña no esté bloqueada.
 * - Una operación denegada no modifica ninguna fila.
 */
class CampaignWriteAuthorizationTest extends ProducerTestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}> rol, plan, familia de rutas
     */
    public static function authorizedOwners(): array
    {
        return [
            'bodega' => ['winery', 'none', 'winery'],
            'productor con plan' => ['producer', 'subscribed', 'producer'],
            'productor sin plan' => ['producer', 'none', 'producer'],
            'productor con beta caducada' => ['producer', 'expired', 'winery'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: int}> rol del propietario, familia, rol del intruso, estado
     */
    public static function foreignEditors(): array
    {
        return [
            'productor ← otro productor' => ['producer', 'producer', 'producer', 404],
            'bodega ← otra bodega' => ['winery', 'winery', 'winery', 404],
            'productor ← bodega' => ['producer', 'producer', 'winery', 404],
            'bodega ← productor' => ['winery', 'winery', 'producer', 404],
            'productor ← viticultor' => ['producer', 'producer', 'viticulturist', 403],
            'bodega ← supervisor' => ['winery', 'winery', 'supervisor', 403],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unauthorizedRoles(): array
    {
        return ['viticultor' => ['viticulturist'], 'supervisor' => ['supervisor'], 'administrador' => ['admin']];
    }

    // ── Edición ──────────────────────────────────────────────────────────────

    #[DataProvider('authorizedOwners')]
    public function test_the_owner_saves_an_unlocked_campaign(string $role, string $plan, string $family): void
    {
        $owner = $this->userOn($role, $plan);
        $campaign = $this->campaignOf($owner);

        $response = $this->livewireCall($owner, $this->page($family, 'edit', $campaign), 'edit', 'save', [], ['name' => 'Renombrada']);

        $response->assertOk();
        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id, 'name' => 'Renombrada']);
    }

    #[DataProvider('authorizedOwners')]
    public function test_a_campaign_locked_after_the_form_was_opened_cannot_be_saved(string $role, string $plan, string $family): void
    {
        $owner = $this->userOn($role, $plan);
        $campaign = $this->campaignOf($owner);
        $component = Livewire::actingAs($owner)->test(Edit::class, ['campaign' => $campaign]);

        Campaign::whereKey($campaign->id)->update(['locked_at' => now()]);
        $before = $this->tableState();

        $component->set('name', 'Editada tras el bloqueo')->call('save')->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_campaign_locked_after_the_form_was_opened_is_refused_by_the_livewire_endpoint(): void
    {
        $owner = $this->userOn('producer', 'none');
        $campaign = $this->campaignOf($owner);
        $snapshot = $this->snapshotOf($owner, $this->page('producer', 'edit', $campaign), 'edit');

        Campaign::whereKey($campaign->id)->update(['locked_at' => now()]);
        $before = $this->tableState();

        $this->postToLivewire($owner, $snapshot, 'save', [], ['name' => 'Editada tras el bloqueo'])->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    #[DataProvider('foreignEditors')]
    public function test_a_reused_edit_snapshot_cannot_change_the_campaign_of_another_owner(string $ownerRole, string $family, string $intruderRole, int $expected): void
    {
        $owner = $this->userOn($ownerRole, 'none');
        $campaign = $this->campaignOf($owner);
        $snapshot = $this->snapshotOf($owner, $this->page($family, 'edit', $campaign), 'edit');
        $intruder = $this->userOn($intruderRole, 'subscribed');
        $before = $this->tableState();

        $this->postToLivewire($intruder, $snapshot, 'save', [], ['name' => 'Editada por un intruso'])->assertStatus($expected);

        $this->assertSame($before, $this->tableState());
    }

    // ── Creación ─────────────────────────────────────────────────────────────

    #[DataProvider('authorizedOwners')]
    public function test_bodega_and_productor_create_a_campaign(string $role, string $plan, string $family): void
    {
        $user = $this->userOn($role, $plan);

        $response = $this->livewireCall($user, $this->page($family, 'create'), 'create', 'save', [], $this->newCampaignData(2041));

        $response->assertOk();
        $this->assertDatabaseHas('campaigns', ['viticulturist_id' => $user->id, 'year' => 2041]);
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_a_reused_create_snapshot_cannot_create_a_campaign_under_an_unauthorized_role(string $role): void
    {
        $snapshot = $this->snapshotOf($this->userOn('winery', 'none'), $this->page('winery', 'create'), 'create');
        $intruder = $this->userOn($role, 'subscribed');
        $before = $this->tableState();

        $this->postToLivewire($intruder, $snapshot, 'save', [], $this->newCampaignData(2042))->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_guest_cannot_create_through_a_reused_snapshot(): void
    {
        $snapshot = $this->snapshotOf($this->userOn('producer', 'none'), $this->page('producer', 'create'), 'create');
        $before = $this->tableState();

        $this->postToLivewire(null, $snapshot, 'save', [], $this->newCampaignData(2044))->assertUnauthorized();

        $this->assertSame($before, $this->tableState());
    }

    // ── Listado ──────────────────────────────────────────────────────────────

    #[DataProvider('authorizedOwners')]
    public function test_the_owner_toggles_and_deletes_an_unlocked_campaign(string $role, string $plan, string $family): void
    {
        $owner = $this->userOn($role, $plan);
        $campaign = $this->campaignOf($owner, ['active' => true]);

        Livewire::actingAs($owner)->test(Index::class)->call('toggleActive', $campaign->id)->assertOk();
        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id, 'active' => false]);

        Livewire::actingAs($owner)->test(Index::class)->call('toggleActive', $campaign->id)->assertOk();
        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id, 'active' => true]);

        Livewire::actingAs($owner)->test(Index::class)->call('delete', $campaign->id)->assertOk();
        $this->assertDatabaseMissing('campaigns', ['id' => $campaign->id]);
    }

    #[DataProvider('authorizedOwners')]
    public function test_a_locked_campaign_cannot_change_its_active_state_from_the_list(string $role, string $plan, string $family): void
    {
        $owner = $this->userOn($role, $plan);
        $active = $this->campaignOf($owner, ['year' => 2020, 'active' => true, 'locked_at' => now()]);
        $closed = $this->campaignOf($owner, ['year' => 2019, 'active' => false, 'locked_at' => now()]);
        $before = $this->tableState();

        foreach ([$active, $closed] as $campaign) {
            Livewire::actingAs($owner)->test(Index::class)->call('toggleActive', $campaign->id)->assertForbidden();
        }

        $this->assertSame($before, $this->tableState());
    }

    #[DataProvider('authorizedOwners')]
    public function test_a_locked_campaign_cannot_be_deleted_from_the_list(string $role, string $plan, string $family): void
    {
        $owner = $this->userOn($role, $plan);
        $campaign = $this->campaignOf($owner, ['locked_at' => now()]);
        $before = $this->tableState();

        Livewire::actingAs($owner)->test(Index::class)->call('delete', $campaign->id)->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_campaign_locked_after_the_list_was_opened_is_refused_by_the_livewire_endpoint(): void
    {
        $owner = $this->userOn('producer', 'none');
        $campaign = $this->campaignOf($owner, ['active' => true]);
        $snapshot = $this->snapshotOf($owner, $this->page('producer', 'index'), 'index');

        Campaign::whereKey($campaign->id)->update(['locked_at' => now()]);
        $before = $this->tableState();

        $this->postToLivewire($owner, $snapshot, 'toggleActive', [$campaign->id])->assertForbidden();
        $this->postToLivewire($owner, $snapshot, 'delete', [$campaign->id])->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_a_reused_list_snapshot_cannot_operate_under_an_unauthorized_role(string $role): void
    {
        $snapshot = $this->snapshotOf($this->userOn('producer', 'none'), $this->page('producer', 'index'), 'index');
        $intruder = $this->userOn($role, 'subscribed');
        $own = $this->campaignOf($intruder, ['active' => true]);
        $before = $this->tableState();

        $this->postToLivewire($intruder, $snapshot, 'toggleActive', [$own->id])->assertForbidden();
        $this->postToLivewire($intruder, $snapshot, 'delete', [$own->id])->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    #[DataProvider('authorizedOwners')]
    public function test_the_list_only_offers_the_write_actions_the_server_would_accept(string $role, string $plan, string $family): void
    {
        $owner = $this->userOn($role, $plan);
        $open = $this->campaignOf($owner, ['year' => 2021, 'active' => false]);
        $locked = $this->campaignOf($owner, ['year' => 2020, 'active' => false, 'locked_at' => now()]);

        $html = $this->actingAs($owner)->get($this->page($family, 'index'))->assertOk()->getContent();

        $this->assertStringContainsString("toggleActive({$open->id})", $html);
        $this->assertStringContainsString("delete({$open->id})", $html);
        $this->assertStringNotContainsString("toggleActive({$locked->id})", $html);
        $this->assertStringNotContainsString("delete({$locked->id})", $html);
        $this->assertStringContainsString('Bloqueada', $html);
    }

    // ── Concurrencia: la fila se lee bajo bloqueo antes de escribir ───────────

    public function test_saving_an_edit_reads_the_campaign_under_a_row_lock_before_writing(): void
    {
        $owner = $this->userOn('producer', 'none');
        $campaign = $this->campaignOf($owner);
        $component = Livewire::actingAs($owner)->test(Edit::class, ['campaign' => $campaign]);

        $statements = $this->statementsDuring(fn () => $component->set('name', 'Con bloqueo')->call('save'));

        $this->assertLockPrecedesTheFirstWrite($statements);
    }

    public function test_toggling_the_active_state_reads_the_campaign_under_a_row_lock_before_writing(): void
    {
        $owner = $this->userOn('producer', 'none');
        $campaign = $this->campaignOf($owner, ['active' => false]);

        $statements = $this->statementsDuring(fn () => Livewire::actingAs($owner)->test(Index::class)->call('toggleActive', $campaign->id));

        $this->assertLockPrecedesTheFirstWrite($statements);
    }

    public function test_deleting_a_campaign_reads_it_under_a_row_lock_before_writing(): void
    {
        $owner = $this->userOn('producer', 'none');
        $campaign = $this->campaignOf($owner);

        $statements = $this->statementsDuring(fn () => Livewire::actingAs($owner)->test(Index::class)->call('delete', $campaign->id));

        $this->assertLockPrecedesTheFirstWrite($statements);
    }

    // ── Utilidades ───────────────────────────────────────────────────────────

    private function userOn(string $role, string $plan): User
    {
        $attributes = ['role' => $role, 'email_verified_at' => now(), 'is_beta_user' => false, 'beta_ends_at' => null];

        $attributes = match ($plan) {
            'expired' => ['is_beta_user' => true, 'beta_ends_at' => now()->subDay()] + $attributes,
            default => $attributes,
        };

        $user = User::factory()->create($attributes);

        if ($plan === 'subscribed') {
            Subscription::factory()->active()->create(['user_id' => $user->id]);
        }

        return $user;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function campaignOf(User $owner, array $attributes = []): Campaign
    {
        return Campaign::factory()->forViticulturist($owner)->create($attributes + ['name' => 'Vendimia 2022', 'year' => 2022, 'locked_at' => null]);
    }

    /**
     * @return array<string, string>
     */
    private function newCampaignData(int $year): array
    {
        return ['name' => "Vendimia {$year}", 'year' => (string) $year, 'start_date' => "{$year}-08-01", 'end_date' => "{$year}-11-30"];
    }

    private function page(string $family, string $operation, ?Campaign $campaign = null): string
    {
        $prefix = $family === 'producer' ? 'producer.winery-campaigns' : 'winery.campaigns';

        return route("{$prefix}.{$operation}", $operation === 'edit' ? [$campaign] : []);
    }

    /**
     * Estado completo de la tabla (todas las filas y todas sus columnas): una operación denegada no debe cambiar nada.
     *
     * @return array<int, array<string, mixed>>
     */
    private function tableState(): array
    {
        return DB::table('campaigns')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /**
     * @return array<int, string>
     */
    private function statementsDuring(callable $action): array
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower($query->sql);
        });
        $action();

        return $statements;
    }

    /**
     * @param array<int, string> $statements
     */
    private function assertLockPrecedesTheFirstWrite(array $statements): void
    {
        $lock = collect($statements)->search(fn (string $sql) => str_contains($sql, 'from `campaigns`') && str_ends_with($sql, 'for update'));
        $write = collect($statements)->search(fn (string $sql) => preg_match('/^(update|delete from) `campaigns`/', $sql) === 1);

        $this->assertNotFalse($lock, 'La campaña no se relee con SELECT … FOR UPDATE.');
        $this->assertNotFalse($write, 'La operación no escribió en campaigns.');
        $this->assertLessThan($write, $lock, 'El bloqueo de fila debe preceder a la primera escritura.');
    }

    /**
     * Llama a una acción con el snapshot de la página que el propio usuario abre.
     *
     * @param array<int, mixed>     $params
     * @param array<string, string> $updates
     */
    private function livewireCall(User $user, string $pageUrl, string $component, string $method, array $params = [], array $updates = []): TestResponse
    {
        return $this->postToLivewire($user, $this->snapshotOf($user, $pageUrl, $component), $method, $params, $updates);
    }

    private function snapshotOf(User $user, string $pageUrl, string $component): string
    {
        $page = $this->actingAs($user)->get($pageUrl)->assertOk();

        preg_match_all('/wire:snapshot="([^"]*)"/', $page->getContent(), $matches);
        $name = $component === 'index' ? 'harvest.campaigns' : "campaigns.{$component}";
        $snapshot = collect($matches[1])
            ->map(fn (string $raw) => html_entity_decode($raw, ENT_QUOTES))
            ->first(fn (string $json) => str_ends_with((string) json_decode($json, true)['memo']['name'], $name));
        $this->assertNotNull($snapshot, "La página {$pageUrl} no trae el componente {$component}.");

        return $snapshot;
    }

    /**
     * Envía el snapshot al endpoint real de Livewire con la sesión que se indique (null = invitado).
     * El snapshot está firmado, pero no pertenece a ningún usuario.
     *
     * @param array<int, mixed>     $params
     * @param array<string, string> $updates
     */
    private function postToLivewire(?User $user, string $snapshot, string $method, array $params = [], array $updates = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $request = $user ? $this->actingAs($user) : $this;

        return $request->withHeaders(['X-Livewire' => 'true'])->postJson(
            '/'.ltrim(app(HandleRequests::class)->getUpdateUri(), '/'),
            ['components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => [['path' => '', 'method' => $method, 'params' => $params]]]]]
        );
    }
}
