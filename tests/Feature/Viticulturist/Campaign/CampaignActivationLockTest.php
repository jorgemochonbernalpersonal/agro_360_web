<?php

namespace Tests\Feature\Viticulturist\Campaign;

use App\Livewire\Viticulturist\Campaign\Create;
use App\Livewire\Viticulturist\Campaign\Edit;
use App\Livewire\Viticulturist\Campaign\Index;
use App\Livewire\Viticulturist\Campaign\Show;
use App\Models\Campaign;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * Una campaña con `locked_at` está bloqueada (decisión D1): no se activa directamente ni se edita desde el módulo de
 * campo. La comprobación se hace en la propia acción Livewire, sobre el estado persistido y bajo bloqueo de fila:
 * ni el middleware de la ruta ni mount() se repiten en /livewire/update, y un snapshot no pertenece a ningún usuario.
 */
class CampaignActivationLockTest extends ProducerTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function owners(): array
    {
        return ['viticultor' => ['viticulturist'], 'productor' => ['producer']];
    }

    // ── Detalle: activar ─────────────────────────────────────────────────────

    #[DataProvider('owners')]
    public function test_the_detail_activates_an_unlocked_campaign_and_leaves_a_single_active_one(string $role): void
    {
        $owner = $this->owner($role);
        $current = $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);

        Livewire::actingAs($owner)->test(Show::class, ['campaign' => $target])
            ->call('activate')
            ->assertDispatched('toast', type: 'success');

        $this->assertSame([$target->id], $this->activeIds($owner));
        $this->assertFalse($current->fresh()->active);
    }

    #[DataProvider('owners')]
    public function test_the_detail_refuses_to_activate_a_locked_campaign_and_changes_nothing(string $role): void
    {
        $owner = $this->owner($role);
        $this->campaign($owner, 2023, true);
        $locked = $this->campaign($owner, 2022, false, true);
        $before = $this->tableState();

        $component = Livewire::actingAs($owner)->test(Show::class, ['campaign' => $locked])->call('activate');

        $this->assertSame($before, $this->tableState());
        $component->assertDispatched('toast', type: 'error');
    }

    #[DataProvider('owners')]
    public function test_a_campaign_locked_after_opening_the_detail_cannot_be_activated(string $role): void
    {
        $owner = $this->owner($role);
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $component = Livewire::actingAs($owner)->test(Show::class, ['campaign' => $target]);

        Campaign::whereKey($target->id)->update(['locked_at' => now()]);
        $before = $this->tableState();
        $component->call('activate');

        $this->assertSame($before, $this->tableState());
        $component->assertDispatched('toast', type: 'error');
    }

    public function test_another_owner_cannot_activate_a_campaign_reusing_the_snapshot_of_its_detail(): void
    {
        $owner = $this->makeProducer();
        $intruder = $this->makeOtherProducer();
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $this->campaign($intruder, 2023, true);
        $snapshot = $this->snapshotOf($owner, route('producer.campaign.show', $target), 'viticulturist.campaign.show');
        $before = $this->tableState();

        $this->postToLivewire($intruder, $snapshot, 'activate');

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_role_without_field_access_cannot_run_the_detail_action_with_a_replayed_snapshot(): void
    {
        $owner = $this->makeProducer();
        $winery = $this->makeWinery();
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $snapshot = $this->snapshotOf($owner, route('producer.campaign.show', $target), 'viticulturist.campaign.show');
        $before = $this->tableState();

        $this->postToLivewire($winery, $snapshot, 'activate')->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    public function test_the_detail_offers_activation_only_for_unlocked_inactive_campaigns(): void
    {
        $owner = $this->makeProducer();
        $open = $this->campaign($owner, 2022, false);
        $locked = $this->campaign($owner, 2021, false, true);

        Livewire::actingAs($owner)->test(Show::class, ['campaign' => $open])->assertSeeHtml('data-cy="activate-campaign-button"');
        Livewire::actingAs($owner)->test(Show::class, ['campaign' => $locked])->assertDontSeeHtml('data-cy="activate-campaign-button"');
    }

    public function test_the_detail_rereads_the_campaign_with_a_row_lock_inside_a_transaction_before_writing(): void
    {
        $owner = $this->makeProducer();
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $component = Livewire::actingAs($owner)->test(Show::class, ['campaign' => $target]);

        $this->assertLockedReadPrecedesTheFirstWrite($this->observe(fn () => $component->call('activate')));
    }

    // ── Listado: activar o desactivar ────────────────────────────────────────

    #[DataProvider('owners')]
    public function test_the_list_activates_an_unlocked_campaign_and_leaves_a_single_active_one(string $role): void
    {
        $owner = $this->owner($role);
        $current = $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);

        Livewire::actingAs($owner)->test(Index::class)->call('toggleActive', $target->id);

        $this->assertSame([$target->id], $this->activeIds($owner));
        $this->assertFalse($current->fresh()->active);
    }

    public function test_the_list_deactivates_an_unlocked_active_campaign(): void
    {
        $owner = $this->makeProducer();
        $current = $this->campaign($owner, 2023, true);

        Livewire::actingAs($owner)->test(Index::class)->call('toggleActive', $current->id)->assertDispatched('toast', type: 'success');

        $this->assertSame([], $this->activeIds($owner));
    }

    #[DataProvider('owners')]
    public function test_the_list_refuses_to_toggle_a_locked_campaign_and_changes_nothing(string $role): void
    {
        $owner = $this->owner($role);
        $this->campaign($owner, 2023, true);
        $locked = $this->campaign($owner, 2022, false, true);
        $before = $this->tableState();

        $component = Livewire::actingAs($owner)->test(Index::class)->call('toggleActive', $locked->id);

        $this->assertSame($before, $this->tableState());
        $component->assertDispatched('toast', type: 'error');
    }

    public function test_a_campaign_locked_after_opening_the_list_cannot_be_toggled(): void
    {
        $owner = $this->makeProducer();
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $component = Livewire::actingAs($owner)->test(Index::class);

        Campaign::whereKey($target->id)->update(['locked_at' => now()]);
        $before = $this->tableState();
        $component->call('toggleActive', $target->id);

        $this->assertSame($before, $this->tableState());
        $component->assertDispatched('toast', type: 'error');
    }

    public function test_the_list_does_not_toggle_a_foreign_campaign(): void
    {
        $owner = $this->makeProducer();
        $foreign = $this->campaign($this->makeOtherProducer(), 2022, false);
        $snapshot = $this->snapshotOf($owner, route('producer.campaign.index'), 'viticulturist.campaign');
        $before = $this->tableState();

        $this->postToLivewire($owner, $snapshot, 'toggleActive', [$foreign->id])->assertNotFound();

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_role_without_field_access_cannot_toggle_its_own_campaign_with_a_replayed_list_snapshot(): void
    {
        $producer = $this->makeProducer();
        $winery = $this->makeWinery();
        $own = $this->campaign($winery, 2022, false);
        $snapshot = $this->snapshotOf($producer, route('producer.campaign.index'), 'viticulturist.campaign');
        $before = $this->tableState();

        $this->postToLivewire($winery, $snapshot, 'toggleActive', [$own->id])->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    public function test_the_list_rereads_the_campaign_with_a_row_lock_inside_a_transaction_before_writing(): void
    {
        $owner = $this->makeProducer();
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $component = Livewire::actingAs($owner)->test(Index::class);

        $this->assertLockedReadPrecedesTheFirstWrite($this->observe(fn () => $component->call('toggleActive', $target->id)));
    }

    // ── Edición: guardar con active=true ─────────────────────────────────────

    #[DataProvider('owners')]
    public function test_a_locked_campaign_cannot_open_the_edit_form(string $role): void
    {
        $owner = $this->owner($role);
        $locked = $this->campaign($owner, 2022, false, true);

        Livewire::actingAs($owner)->test(Edit::class, ['campaign' => $locked])->assertForbidden();
    }

    #[DataProvider('owners')]
    public function test_saving_an_unlocked_campaign_with_active_updates_it_and_leaves_a_single_active_one(string $role): void
    {
        $owner = $this->owner($role);
        $current = $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);

        Livewire::actingAs($owner)->test(Edit::class, ['campaign' => $target])
            ->set('name', 'Vendimia renombrada')
            ->set('active', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Vendimia renombrada', $target->fresh()->name);
        $this->assertSame([$target->id], $this->activeIds($owner));
        $this->assertFalse($current->fresh()->active);
    }

    #[DataProvider('owners')]
    public function test_a_campaign_locked_after_opening_the_edit_form_is_not_saved_nor_activated(string $role): void
    {
        $owner = $this->owner($role);
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $component = Livewire::actingAs($owner)->test(Edit::class, ['campaign' => $target]);

        Campaign::whereKey($target->id)->update(['locked_at' => now()]);
        $before = $this->tableState();
        $component->set('name', 'Editada tras el bloqueo')->set('active', true)->call('save');

        $this->assertSame($before, $this->tableState());
    }

    public function test_another_owner_cannot_save_a_campaign_reusing_the_snapshot_of_its_edit_form(): void
    {
        $owner = $this->makeProducer();
        $intruder = $this->makeOtherProducer();
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $this->campaign($intruder, 2023, true);
        $snapshot = $this->snapshotOf($owner, route('producer.campaign.edit', $target), 'viticulturist.campaign.edit');
        $before = $this->tableState();

        $this->postToLivewire($intruder, $snapshot, 'save', [], ['name' => 'Cambiada por otro', 'active' => true]);

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_role_without_field_access_cannot_save_with_a_replayed_edit_snapshot(): void
    {
        $owner = $this->makeProducer();
        $winery = $this->makeWinery();
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $snapshot = $this->snapshotOf($owner, route('producer.campaign.edit', $target), 'viticulturist.campaign.edit');
        $before = $this->tableState();

        $this->postToLivewire($winery, $snapshot, 'save', [], ['name' => 'Cambiada por la bodega'])->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    public function test_saving_rereads_the_campaign_with_a_row_lock_inside_a_transaction_before_writing(): void
    {
        $owner = $this->makeProducer();
        $this->campaign($owner, 2023, true);
        $target = $this->campaign($owner, 2022, false);
        $component = Livewire::actingAs($owner)->test(Edit::class, ['campaign' => $target])->set('active', true);

        $this->assertLockedReadPrecedesTheFirstWrite($this->observe(fn () => $component->call('save')));
    }

    // ── Alta: la invariante de una sola activa se conserva ───────────────────

    #[DataProvider('owners')]
    public function test_creating_an_active_campaign_leaves_a_single_active_one(string $role): void
    {
        $owner = $this->owner($role);
        $this->campaign($owner, 2022, true);

        Livewire::actingAs($owner)->test(Create::class)
            ->set('name', 'Vendimia nueva')
            ->set('year', '2024')
            ->set('active', true)
            ->call('save')
            ->assertHasNoErrors();

        $created = Campaign::forViticulturist($owner->id)->forYear(2024)->firstOrFail();
        $this->assertSame([$created->id], $this->activeIds($owner));
    }

    // ── Utilidades ───────────────────────────────────────────────────────────

    private function owner(string $role): User
    {
        return $role === 'producer'
            ? $this->makeProducer()
            : User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => false]);
    }

    private function campaign(User $owner, int $year, bool $active, bool $locked = false): Campaign
    {
        $signed = $locked ? [
            'mid_validation_signed' => true,
            'mid_validation_date' => now()->subDays(40),
            'mid_validation_user_id' => $owner->id,
            'final_validation_signed' => true,
            'final_validation_date' => now()->subDays(30),
            'final_validation_user_id' => $owner->id,
            'locked_at' => now()->subDays(30),
        ] : [];

        return Campaign::factory()->forViticulturist($owner)->create(
            $signed + ['name' => "Campaña {$year}", 'year' => $year, 'active' => $active, 'locked_at' => null]
        );
    }

    /**
     * @return array<int, int>
     */
    private function activeIds(User $owner): array
    {
        return Campaign::forViticulturist($owner->id)->where('active', true)->pluck('id')->all();
    }

    /**
     * Estado completo de la tabla: una operación denegada no debe cambiar ninguna fila ni desactivar otras campañas.
     *
     * @return array<int, array<string, mixed>>
     */
    private function tableState(): array
    {
        return DB::table('campaigns')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /**
     * @return array<int, array{sql: string, level: int}> sentencias de la acción y nivel de transacción al ejecutarlas
     */
    private function observe(callable $action): array
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = ['sql' => strtolower($query->sql), 'level' => DB::transactionLevel()];
        });
        $baseline = DB::transactionLevel();
        $action();

        return array_map(fn (array $statement) => $statement + ['baseline' => $baseline], $statements);
    }

    /**
     * @param array<int, array{sql: string, level: int, baseline: int}> $statements
     */
    private function assertLockedReadPrecedesTheFirstWrite(array $statements): void
    {
        $lock = collect($statements)->search(fn (array $s) => str_contains($s['sql'], 'from `campaigns`') && str_ends_with($s['sql'], 'for update'));
        $write = collect($statements)->search(fn (array $s) => str_starts_with($s['sql'], 'update `campaigns`'));

        $this->assertNotFalse($lock, 'La campaña no se relee con SELECT … FOR UPDATE.');
        $this->assertNotFalse($write, 'La operación no escribió en campaigns.');
        $this->assertLessThan($write, $lock, 'El bloqueo de fila debe preceder a la primera escritura.');
        $this->assertGreaterThan($statements[$lock]['baseline'], $statements[$lock]['level'], 'La lectura con bloqueo debe ir dentro de una transacción de la acción.');
    }

    private function snapshotOf(User $user, string $pageUrl, string $component): string
    {
        $page = $this->actingAs($user)->get($pageUrl)->assertOk();

        preg_match_all('/wire:snapshot="([^"]*)"/', $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $raw) => html_entity_decode($raw, ENT_QUOTES))
            ->first(fn (string $json) => json_decode($json, true)['memo']['name'] === $component);
        $found = collect($matches[1])->map(fn (string $raw) => json_decode(html_entity_decode($raw, ENT_QUOTES), true)['memo']['name'])->implode(', ');
        $this->assertNotNull($snapshot, "La página {$pageUrl} no trae el componente {$component} (trae: {$found}).");

        return $snapshot;
    }

    /**
     * Envía el snapshot al endpoint real de Livewire con la sesión indicada. Está firmado, pero no pertenece a nadie.
     *
     * @param array<int, mixed>    $params
     * @param array<string, mixed> $updates
     */
    private function postToLivewire(User $user, string $snapshot, string $method, array $params = [], array $updates = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->withHeaders(['X-Livewire' => 'true'])->postJson(
            '/'.ltrim(app(HandleRequests::class)->getUpdateUri(), '/'),
            ['components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => [['path' => '', 'method' => $method, 'params' => $params]]]]]
        );
    }
}
