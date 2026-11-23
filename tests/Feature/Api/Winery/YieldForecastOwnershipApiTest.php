<?php

namespace Tests\Feature\Api\Winery;

use App\Models\Campaign;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\User;
use App\Models\WineryViticulturist;
use App\Models\WineryYieldForecast;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Contrato de propiedad y vinculación de las previsiones de rendimiento de Bodega (SEG-API-YIELD-FORECAST-OWNERSHIP).
 *
 * Una previsión solo puede referenciar a un viticultor vinculado a la bodega (o a sí misma si es Productor) y una
 * plantación y una campaña que pertenezcan a ESE MISMO viticultor. Un identificador ajeno y uno inexistente son
 * indistinguibles, y las respuestas no contienen nombres de usuarios o campañas fuera del ámbito de la bodega.
 * Los tres alias (`yield-forecasts`, `harvest-forecasts`, `vitic-estimates`) comparten controlador y contrato.
 * Toda denegación comprueba además que la tabla de previsiones queda idéntica.
 */
class YieldForecastOwnershipApiTest extends TestCase
{
    use RefreshDatabase;

    private const PRIVATE_NAME = 'Nombre privado del ajeno';

    private const PRIVATE_CAMPAIGN = 'Campaña reservada del ajeno';

    private const ALL = ['viticulturist_id', 'plot_planting_id', 'campaign_id'];

    private User $winery;

    /** @var array{user: User, plot: Plot, planting: PlotPlanting, campaign: Campaign} */
    private array $a;

    /** @var array{user: User, plot: Plot, planting: PlotPlanting, campaign: Campaign} */
    private array $b;

    /** @var array{user: User, plot: Plot, planting: PlotPlanting, campaign: Campaign} */
    private array $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->winery = $this->account('winery', 'Bodega A');
        $this->a = $this->viticulturist('Viticultor A', 'Campaña de A');
        $this->b = $this->viticulturist('Viticultor B', 'Campaña de B');
        $this->stranger = $this->viticulturist(self::PRIVATE_NAME, self::PRIVATE_CAMPAIGN);
        $this->link($this->winery, $this->a['user']);
        $this->link($this->winery, $this->b['user']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function endpoints(): array
    {
        return [
            'yield-forecasts' => ['/api/v1/winery/yield-forecasts'],
            'harvest-forecasts' => ['/api/v1/winery/harvest-forecasts'],
            'vitic-estimates' => ['/api/v1/winery/vitic-estimates'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function deletableEndpoints(): array
    {
        return array_intersect_key(self::endpoints(), array_flip(['yield-forecasts', 'harvest-forecasts']));
    }

    // ── POST: acceso legítimo y referencias ajenas ──────────────────────────

    #[DataProvider('endpoints')]
    public function test_store_with_linked_viticulturist_planting_and_campaign_keeps_the_response_contract(string $url): void
    {
        Sanctum::actingAs($this->winery, ['*']);

        $response = $this->postJson($url, $this->payload($this->ids($this->a)))->assertCreated();

        $response->assertJsonPath('data.viticulturist_name', 'Viticultor A')->assertJsonPath('data.campaign_name', 'Campaña de A');
        $this->assertSame(
            ['id', 'viticulturist_id', 'viticulturist_name', 'plot_planting_id', 'campaign_id', 'campaign_name', 'vintage_year', 'estimated_kg',
                'estimation_date', 'status', 'is_confirmed', 'received_kg', 'execution_percentage', 'exceeds_forecast', 'notes', 'created_at'],
            array_keys($response->json('data'))
        );
        $this->assertSame($this->winery->id, WineryYieldForecast::firstOrFail()->winery_id);
    }

    #[DataProvider('endpoints')]
    public function test_store_denies_an_unlinked_viticulturist_with_its_own_planting_and_campaign(string $url): void
    {
        Sanctum::actingAs($this->winery, ['*']);

        $this->deniedStore($url, $this->ids($this->stranger), self::ALL);
    }

    #[DataProvider('endpoints')]
    public function test_store_denies_a_foreign_planting_or_campaign_with_a_linked_viticulturist(string $url): void
    {
        Sanctum::actingAs($this->winery, ['*']);

        $this->deniedStore($url, $this->ids($this->a, $this->stranger), ['plot_planting_id']);
        $this->deniedStore($url, $this->ids($this->a, null, $this->stranger), ['campaign_id']);
    }

    #[DataProvider('endpoints')]
    public function test_store_denies_crossed_ids_that_belong_to_different_linked_viticulturists(string $url): void
    {
        Sanctum::actingAs($this->winery, ['*']);

        $this->deniedStore($url, $this->ids($this->a, $this->b, $this->b), ['plot_planting_id', 'campaign_id']);
        $this->deniedStore($url, $this->ids($this->a, $this->b, $this->a), ['plot_planting_id']);
        $this->deniedStore($url, $this->ids($this->a, $this->a, $this->b), ['campaign_id']);
    }

    #[DataProvider('endpoints')]
    public function test_store_denies_an_administrator_id_as_viticulturist_without_disclosing_the_name(string $url): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Nombre del administrador']);
        Sanctum::actingAs($this->winery, ['*']);

        $response = $this->deniedStore($url, ['viticulturist_id' => $admin->id] + $this->ids($this->a), self::ALL);

        $this->assertStringNotContainsString('Nombre del administrador', $response->getContent());
    }

    #[DataProvider('endpoints')]
    public function test_foreign_and_nonexistent_identifiers_are_indistinguishable(string $url): void
    {
        Sanctum::actingAs($this->winery, ['*']);
        $nonexistent = ['viticulturist_id' => 9_999_991, 'plot_planting_id' => 9_999_992, 'campaign_id' => 9_999_993];

        $foreign = $this->deniedStore($url, $this->ids($this->stranger), self::ALL);
        $missing = $this->deniedStore($url, $nonexistent, self::ALL);
        $foreignCampaign = $this->deniedStore($url, $this->ids($this->a, null, $this->stranger), ['campaign_id']);
        $missingCampaign = $this->deniedStore($url, ['campaign_id' => 9_999_993] + $this->ids($this->a), ['campaign_id']);

        $this->assertSame($missing->json(), $foreign->json());
        $this->assertSame($missingCampaign->json(), $foreignCampaign->json());
    }

    // ── PUT ─────────────────────────────────────────────────────────────────

    #[DataProvider('endpoints')]
    public function test_update_changes_the_content_of_an_own_forecast(string $url): void
    {
        $forecast = $this->forecast($this->winery, $this->ids($this->a));
        Sanctum::actingAs($this->winery, ['*']);

        $this->putJson($url.'/'.$forecast->id, ['estimated_kg' => 2500, 'status' => 'confirmed', 'notes' => 'ok'])
            ->assertOk()->assertJsonPath('data.viticulturist_name', 'Viticultor A')->assertJsonPath('data.status', 'confirmed');
        $this->assertSame('ok', $forecast->fresh()->notes);
    }

    #[DataProvider('endpoints')]
    public function test_update_denies_repointing_a_valid_forecast_to_foreign_data(string $url): void
    {
        $forecast = $this->forecast($this->winery, $this->ids($this->a));
        Sanctum::actingAs($this->winery, ['*']);

        $this->deniedUpdate($url, $forecast, ['campaign_id' => $this->stranger['campaign']->id], ['campaign_id']);
        $this->deniedUpdate($url, $forecast, ['plot_planting_id' => $this->stranger['planting']->id], ['plot_planting_id']);
        $this->deniedUpdate($url, $forecast, $this->ids($this->stranger), self::ALL);
        $this->deniedUpdate($url, $forecast, ['viticulturist_id' => $this->winery->id], self::ALL);
    }

    #[DataProvider('endpoints')]
    public function test_update_requires_the_resulting_combination_to_be_coherent(string $url): void
    {
        $forecast = $this->forecast($this->winery, $this->ids($this->a));
        Sanctum::actingAs($this->winery, ['*']);

        $this->deniedUpdate($url, $forecast, ['viticulturist_id' => $this->b['user']->id], ['plot_planting_id', 'campaign_id']);
        $this->deniedUpdate($url, $forecast, ['campaign_id' => $this->b['campaign']->id], ['campaign_id']);
        $this->deniedUpdate($url, $forecast, ['plot_planting_id' => $this->b['planting']->id], ['plot_planting_id']);

        $this->putJson($url.'/'.$forecast->id, $this->ids($this->b))->assertOk()->assertJsonPath('data.viticulturist_name', 'Viticultor B');
        $this->assertSame($this->b['campaign']->id, $forecast->fresh()->campaign_id);
    }

    #[DataProvider('endpoints')]
    public function test_update_rejects_null_identifiers_instead_of_failing_in_the_database(string $url): void
    {
        $forecast = $this->forecast($this->winery, $this->ids($this->a));
        Sanctum::actingAs($this->winery, ['*']);

        $this->deniedUpdate($url, $forecast, ['viticulturist_id' => null], self::ALL);
        $this->deniedUpdate($url, $forecast, ['plot_planting_id' => null], ['plot_planting_id']);
        $this->deniedUpdate($url, $forecast, ['campaign_id' => null], ['campaign_id']);
    }

    #[DataProvider('endpoints')]
    public function test_update_cannot_change_the_owning_winery(string $url): void
    {
        $other = $this->account('winery', 'Bodega B');
        $forecast = $this->forecast($this->winery, $this->ids($this->a));
        Sanctum::actingAs($this->winery, ['*']);

        $this->putJson($url.'/'.$forecast->id, ['winery_id' => $other->id, 'notes' => 'x'])->assertOk();

        $this->assertSame($this->winery->id, $forecast->fresh()->winery_id);
    }

    #[DataProvider('endpoints')]
    public function test_another_wineries_forecast_is_not_found_and_nothing_changes(string $url): void
    {
        $other = $this->account('winery', 'Bodega B');
        $this->link($other, $this->a['user']);
        $foreign = $this->forecast($other, $this->ids($this->a));
        Sanctum::actingAs($this->winery, ['*']);
        $before = $this->state();

        $this->putJson($url.'/'.$foreign->id, ['notes' => 'x'])->assertNotFound();
        $this->putJson($url.'/'.$foreign->id, ['campaign_id' => $this->stranger['campaign']->id])->assertNotFound();
        $this->getJson($url.'/'.$foreign->id)->assertNotFound();

        $this->assertSame($before, $this->state());
    }

    #[DataProvider('deletableEndpoints')]
    public function test_delete_only_reaches_the_forecasts_of_the_current_winery(string $url): void
    {
        $other = $this->account('winery', 'Bodega B');
        $foreign = $this->forecast($other, $this->ids($this->a));
        $own = $this->forecast($this->winery, $this->ids($this->a));
        Sanctum::actingAs($this->winery, ['*']);
        $before = $this->state();

        $this->deleteJson($url.'/'.$foreign->id)->assertNotFound();
        $this->assertSame($before, $this->state());
        $this->deleteJson($url.'/'.$own->id)->assertOk();
        $this->assertNull(WineryYieldForecast::find($own->id));
    }

    #[DataProvider('endpoints')]
    public function test_a_removed_link_blocks_identity_changes_but_not_content_edits(string $url): void
    {
        $forecast = $this->forecast($this->winery, $this->ids($this->a));
        $previous = Campaign::factory()->forViticulturist($this->a['user'])->create(['name' => 'Anterior de A', 'year' => now()->year - 1, 'locked_at' => null]);
        WineryViticulturist::where('viticulturist_id', $this->a['user']->id)->delete();
        Sanctum::actingAs($this->winery, ['*']);

        $this->putJson($url.'/'.$forecast->id, ['notes' => 'sigue editable', 'viticulturist_id' => $this->a['user']->id])->assertOk();
        $this->assertSame('sigue editable', $forecast->fresh()->notes);

        $this->deniedUpdate($url, $forecast, ['campaign_id' => $previous->id], self::ALL);
    }

    // ── GET: registros históricos con referencias cruzadas ──────────────────

    #[DataProvider('endpoints')]
    public function test_reading_historical_rows_never_discloses_names_outside_the_linked_scope(string $url): void
    {
        $legit = $this->forecast($this->winery, $this->ids($this->a));
        $unlinked = $this->forecast($this->winery, $this->ids($this->stranger));
        $foreignCampaign = $this->forecast($this->winery, $this->ids($this->a, null, $this->stranger));
        Sanctum::actingAs($this->winery, ['*']);

        $show = $this->getJson($url.'/'.$unlinked->id)->assertOk();
        $this->assertNull($show->json('data.viticulturist_name'));
        $this->assertNull($show->json('data.campaign_name'));
        $this->assertSame($this->stranger['user']->id, $show->json('data.viticulturist_id'));

        $list = $this->getJson($url)->assertOk();
        $rows = collect($list->json('data'))->keyBy('id');
        $this->assertSame('Viticultor A', $rows[$legit->id]['viticulturist_name']);
        $this->assertSame('Campaña de A', $rows[$legit->id]['campaign_name']);
        $this->assertSame('Viticultor A', $rows[$foreignCampaign->id]['viticulturist_name']);
        $this->assertNull($rows[$foreignCampaign->id]['campaign_name']);
        $this->assertNull($rows[$unlinked->id]['viticulturist_name']);
        $this->assertStringNotContainsString(self::PRIVATE_NAME, $list->getContent());
        $this->assertStringNotContainsString(self::PRIVATE_CAMPAIGN, $list->getContent());
        $this->assertStringNotContainsString(self::PRIVATE_CAMPAIGN, $this->getJson($url.'/'.$foreignCampaign->id)->getContent());
    }

    #[DataProvider('endpoints')]
    public function test_filtering_by_an_unlinked_viticulturist_reaches_only_own_rows_and_hides_the_name(string $url): void
    {
        $this->forecast($this->winery, $this->ids($this->stranger));
        $filter = '?viticulturist_id='.$this->stranger['user']->id;

        Sanctum::actingAs($this->winery, ['*']);
        $own = $this->getJson($url.$filter)->assertOk()->assertJsonCount(1, 'data');
        $this->assertNull($own->json('data.0.viticulturist_name'));
        $this->assertStringNotContainsString(self::PRIVATE_NAME, $own->getContent());

        Sanctum::actingAs($this->account('winery', 'Bodega B'), ['*']);
        $this->getJson($url.$filter)->assertOk()->assertJsonCount(0, 'data');
    }

    // ── Capacidad, roles e invitados ────────────────────────────────────────

    #[DataProvider('endpoints')]
    public function test_a_winery_without_the_ability_is_denied_and_nothing_changes(string $url): void
    {
        $forecast = $this->forecast($this->winery, $this->ids($this->a));
        $this->winery->update(['abilities_configured' => true]);
        Sanctum::actingAs($this->winery, ['*']);
        $before = $this->state();

        $this->postJson($url, $this->payload($this->ids($this->a)))->assertForbidden();
        $this->putJson($url.'/'.$forecast->id, ['notes' => 'x'])->assertForbidden();
        $this->getJson($url.'/'.$forecast->id)->assertForbidden();

        $this->assertSame($before, $this->state());
    }

    #[DataProvider('endpoints')]
    public function test_guests_and_unauthorized_roles_are_denied_and_nothing_changes(string $url): void
    {
        $forecast = $this->forecast($this->winery, $this->ids($this->a));
        $before = $this->state();
        $payload = $this->payload($this->ids($this->a));

        $this->postJson($url, $payload)->assertUnauthorized();
        $this->putJson($url.'/'.$forecast->id, ['notes' => 'x'])->assertUnauthorized();
        foreach (['viticulturist', 'supervisor', 'admin'] as $role) {
            Sanctum::actingAs($this->account($role, 'Rol '.$role), ['*']);
            $this->postJson($url, $payload)->assertForbidden();
            $this->putJson($url.'/'.$forecast->id, ['notes' => 'x'])->assertForbidden();
            $this->getJson($url.'/'.$forecast->id)->assertForbidden();
        }

        $this->assertSame($before, $this->state());
    }

    // ── Productor ───────────────────────────────────────────────────────────

    #[DataProvider('endpoints')]
    public function test_a_producer_can_forecast_for_a_linked_viticulturist(string $url): void
    {
        $producer = $this->account('producer', 'Productor');
        $this->link($producer, $this->a['user']);
        Sanctum::actingAs($producer, ['*']);

        $this->postJson($url, $this->payload($this->ids($this->a)))->assertCreated()->assertJsonPath('data.viticulturist_name', 'Viticultor A');
        $this->deniedStore($url, $this->ids($this->a, $this->stranger, $this->stranger), ['plot_planting_id', 'campaign_id']);
        $this->deniedStore($url, $this->ids($this->stranger), self::ALL);
    }

    /**
     * Comportamiento preexistente de la API (igual que la API y la web de recepciones): el Productor puede prever sobre
     * sus propios datos sin vincularse a sí mismo. El formulario web de previsiones lo rechaza en validación: decisión pendiente.
     */
    #[DataProvider('endpoints')]
    public function test_a_producer_keeps_forecasting_on_its_own_data_but_never_on_foreign_data(string $url): void
    {
        $producer = $this->account('producer', 'Productor');
        $own = $this->viticulturist('Productor', 'Campaña propia', $producer);
        Sanctum::actingAs($producer, ['*']);

        $this->postJson($url, $this->payload($this->ids($own)))->assertCreated()->assertJsonPath('data.campaign_name', 'Campaña propia');
        $this->deniedStore($url, $this->ids($own, $this->stranger), ['plot_planting_id']);
        $this->deniedStore($url, $this->ids($own, null, $this->stranger), ['campaign_id']);
        $this->deniedStore($url, $this->ids($this->a), self::ALL);
    }

    // ── Utilidades ──────────────────────────────────────────────────────────

    private function account(string $role, string $name): User
    {
        return User::factory()->create([
            'role' => $role, 'name' => $name, 'email_verified_at' => now(), 'can_login' => true,
            'is_beta_user' => true, 'beta_ends_at' => now()->addYear(), 'beta_access_granted' => true,
        ]);
    }

    private function link(User $winery, User $viticulturist): void
    {
        WineryViticulturist::create([
            'winery_id' => $winery->id, 'viticulturist_id' => $viticulturist->id,
            'source' => WineryViticulturist::SOURCE_OWN, 'assigned_by' => $winery->id,
        ]);
    }

    /**
     * @return array{user: User, plot: Plot, planting: PlotPlanting, campaign: Campaign}
     */
    private function viticulturist(string $name, string $campaignName, ?User $user = null): array
    {
        $user ??= User::factory()->create(['role' => 'viticulturist', 'name' => $name, 'email_verified_at' => now(), 'can_login' => true]);
        Campaign::where('viticulturist_id', $user->id)->delete();
        $plot = Plot::factory()->forViticulturist($user)->create();

        return [
            'user' => $user,
            'plot' => $plot,
            'planting' => PlotPlanting::factory()->create(['plot_id' => $plot->id]),
            'campaign' => Campaign::factory()->forViticulturist($user)->create(['name' => $campaignName, 'year' => now()->year, 'locked_at' => null]),
        ];
    }

    /**
     * @param array{user: User, plot: Plot, planting: PlotPlanting, campaign: Campaign}      $viticulturist
     * @param null|array{user: User, plot: Plot, planting: PlotPlanting, campaign: Campaign} $plantingOf
     * @param null|array{user: User, plot: Plot, planting: PlotPlanting, campaign: Campaign} $campaignOf
     *
     * @return array<string, int>
     */
    private function ids(array $viticulturist, ?array $plantingOf = null, ?array $campaignOf = null): array
    {
        return [
            'viticulturist_id' => $viticulturist['user']->id,
            'plot_planting_id' => ($plantingOf ?? $viticulturist)['planting']->id,
            'campaign_id' => ($campaignOf ?? $viticulturist)['campaign']->id,
        ];
    }

    /**
     * @param array<string, int> $ids
     *
     * @return array<string, mixed>
     */
    private function payload(array $ids): array
    {
        return $ids + ['vintage_year' => now()->year, 'estimated_kg' => 1000, 'estimation_date' => now()->toDateString()];
    }

    /**
     * @param array<string, int> $ids
     */
    private function forecast(User $winery, array $ids): WineryYieldForecast
    {
        return WineryYieldForecast::create($ids + [
            'winery_id' => $winery->id, 'vintage_year' => now()->year, 'estimated_kg' => 500,
            'estimation_date' => now()->toDateString(), 'status' => 'draft',
        ]);
    }

    /**
     * @param array<string, int> $ids
     * @param list<string>       $fields
     */
    private function deniedStore(string $url, array $ids, array $fields): TestResponse
    {
        return $this->denied(fn () => $this->postJson($url, $this->payload($ids)), $fields);
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string>         $fields
     */
    private function deniedUpdate(string $url, WineryYieldForecast $forecast, array $body, array $fields): TestResponse
    {
        return $this->denied(fn () => $this->putJson($url.'/'.$forecast->id, $body), $fields);
    }

    /**
     * Ejecuta la petición y exige un 422 solo con los campos indicados, sin nombres ajenos y sin tocar la tabla.
     *
     * @param list<string> $fields
     */
    private function denied(Closure $request, array $fields): TestResponse
    {
        $before = $this->state();
        $response = $request();

        $response->assertStatus(422);
        $this->assertEqualsCanonicalizing($fields, array_keys($response->json('errors') ?? []));
        $this->assertStringNotContainsString(self::PRIVATE_NAME, $response->getContent());
        $this->assertStringNotContainsString(self::PRIVATE_CAMPAIGN, $response->getContent());
        $this->assertSame($before, $this->state(), 'Una petición denegada no puede modificar previsiones.');

        return $response;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function state(): array
    {
        return DB::table('winery_yield_forecasts')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }
}
