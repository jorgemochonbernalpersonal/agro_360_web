<?php

namespace Tests\Feature\Api\Viticulturist;

use App\Models\AdvisoryMembership;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\Harvest;
use App\Models\Plot;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * Contrato: el Viticultor y el Productor solo pueden asociar registros a campañas propias.
 */
class CampaignOwnershipApiTest extends ProducerTestCase
{
    private const BASE = '/api/v1/viticulturist/';

    private const NONEXISTENT = 999999;

    /** ruta => [tabla, sin campaign_id se asigna la campaña activa] */
    private const ENDPOINTS = [
        'residue-analyses' => ['residue_analyses', true],
        'residue-managements' => ['residue_managements', true],
        'energy-usages' => ['energy_usages', true],
        'campaign-documents' => ['campaign_documents', true],
        'biodiversity-records' => ['biodiversity_records', false],
        'soil-analyses' => ['soil_analyses', false],
        'planned-works' => ['planned_works', false],
        'fertilization-plans' => ['fertilization_plans', true],
        'harvest-declarations' => ['harvest_declarations', true],
        'harvest-byproducts' => ['harvest_byproducts', true],
        'marketed-harvests' => ['marketed_harvests', true],
        'container-returns' => ['phytosanitary_container_returns', true],
        'plot-costs' => ['plot_costs', false],
        'plot-environments' => ['plot_environments', true],
        'subcontracting' => ['subcontractings', false],
        'water-concessions' => ['water_concessions', false],
        'field-applicators' => ['field_applicators', false],
        'advisory-memberships' => ['advisory_memberships', false],
    ];

    /** @return array<string, array{0: string, 1: string}> */
    public static function endpointsByRole(): array
    {
        $cases = [];
        foreach (array_keys(self::ENDPOINTS) as $uri) {
            foreach (['viticulturist', 'producer'] as $role) {
                $cases["{$uri} como {$role}"] = [$uri, $role];
            }
        }

        return $cases;
    }

    #[DataProvider('endpointsByRole')]
    public function test_the_own_campaign_is_accepted(string $uri, string $role): void
    {
        [$owner, $campaign] = $this->ownerWithCampaign($role);
        Sanctum::actingAs($owner, ['*']);

        $this->postJson(self::BASE.$uri, ['campaign_id' => $campaign->id] + $this->payload($uri, $owner))
            ->assertCreated()
            ->assertJsonPath('data.campaign_id', $campaign->id);

        $row = DB::table(self::ENDPOINTS[$uri][0])->sole();
        $this->assertSame($campaign->id, (int) $row->campaign_id);
        $this->assertSame($owner->id, (int) $row->viticulturist_id);
    }

    #[DataProvider('endpointsByRole')]
    public function test_foreign_and_nonexistent_campaigns_get_the_same_422_and_nothing_changes(string $uri, string $role): void
    {
        [$owner] = $this->ownerWithCampaign($role);
        [, $foreign] = $this->ownerWithCampaign($role === 'producer' ? 'viticulturist' : 'producer');
        Sanctum::actingAs($owner, ['*']);
        $payload = $this->payload($uri, $owner);
        $tables = ['campaigns', self::ENDPOINTS[$uri][0]];
        $before = $this->state($tables);

        $foreignResponse = $this->postJson(self::BASE.$uri, ['campaign_id' => $foreign->id] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('campaign_id');
        $missingResponse = $this->postJson(self::BASE.$uri, ['campaign_id' => self::NONEXISTENT] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('campaign_id');

        $this->assertSame(['campaign_id'], array_keys($foreignResponse->json('errors')));
        $this->assertSame($missingResponse->json(), $foreignResponse->json());
        $this->assertSame($before, $this->state($tables));
    }

    #[DataProvider('endpointsByRole')]
    public function test_a_null_or_omitted_campaign_keeps_its_previous_meaning(string $uri, string $role): void
    {
        [$owner, $campaign] = $this->ownerWithCampaign($role);
        Sanctum::actingAs($owner, ['*']);
        [$table, $usesActiveCampaign] = self::ENDPOINTS[$uri];
        $expected = $usesActiveCampaign ? $campaign->id : null;
        $bodies = [['campaign_id' => null] + $this->payload($uri, $owner), $this->payload($uri, $owner)];

        foreach ($bodies as $body) {
            $this->postJson(self::BASE.$uri, $body)->assertCreated()->assertJsonPath('data.campaign_id', $expected);
        }

        $this->assertSame([$expected, $expected], DB::table($table)->orderBy('id')->pluck('campaign_id')->all());
    }

    #[DataProvider('endpointsByRole')]
    public function test_a_campaign_of_a_linked_viticulturist_is_not_an_own_campaign(string $uri, string $role): void
    {
        [$owner] = $this->ownerWithCampaign($role);
        [$grower, $growerCampaign] = $this->ownerWithCampaign('viticulturist');
        WineryViticulturist::create([
            'winery_id' => $owner->id, 'viticulturist_id' => $grower->id,
            'source' => WineryViticulturist::SOURCE_OWN, 'assigned_by' => $owner->id,
        ]);
        Sanctum::actingAs($owner, ['*']);
        $payload = ['campaign_id' => $growerCampaign->id] + $this->payload($uri, $owner);

        $this->postJson(self::BASE.$uri, $payload)->assertUnprocessable()->assertJsonValidationErrors('campaign_id');

        $this->assertSame(0, DB::table(self::ENDPOINTS[$uri][0])->count());
    }

    /** @return array<string, array{0: string}> */
    public static function representativeEndpoints(): array
    {
        return [
            'validación en controlador' => ['residue-analyses'],
            'Form Request' => ['container-returns'],
            'sin regla integer' => ['advisory-memberships'],
        ];
    }

    #[DataProvider('representativeEndpoints')]
    public function test_guests_and_other_roles_are_denied_and_nothing_changes(string $uri): void
    {
        [$owner, $campaign] = $this->ownerWithCampaign('viticulturist');
        $payload = ['campaign_id' => $campaign->id] + $this->payload($uri, $owner);
        $tables = ['campaigns', self::ENDPOINTS[$uri][0]];
        $before = $this->state($tables);

        $this->postJson(self::BASE.$uri, $payload)->assertUnauthorized();
        foreach (['winery', 'supervisor', 'admin'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'can_login' => true, 'email_verified_at' => now()]), ['*']);
            $this->postJson(self::BASE.$uri, $payload)->assertForbidden();
        }

        $this->assertSame($before, $this->state($tables));
    }

    /** @return array{0: User, 1: Campaign} */
    private function ownerWithCampaign(string $role): array
    {
        $user = User::factory()->create(['role' => $role, 'email_verified_at' => now(), 'can_login' => true]);
        Campaign::where('viticulturist_id', $user->id)->delete();
        $campaign = Campaign::factory()->forViticulturist($user)->create([
            'year' => now()->year, 'active' => true, 'locked_at' => null,
        ]);

        return [$user, $campaign];
    }

    /** @return array<string, mixed> Datos válidos sin campaign_id; las referencias son del propio usuario. */
    private function payload(string $uri, User $owner): array
    {
        $date = now()->toDateString();
        $plot = fn () => Plot::factory()->forViticulturist($owner)->create()->id;
        $harvest = fn () => Harvest::factory()->create([
            'activity_id' => AgriculturalActivity::factory()->forViticulturist($owner)->create()->id,
        ])->id;

        return match ($uri) {
            'residue-analyses' => ['analysis_date' => $date, 'laboratory_name' => 'Lab'],
            'residue-managements' => ['date' => $date, 'practice_type' => 'incorporation', 'material_type' => 'pruning_wood'],
            'energy-usages' => ['date' => $date, 'energy_type' => 'diesel', 'unit' => 'liters', 'quantity' => 10],
            'campaign-documents' => ['name' => 'Documento', 'document_type' => 'other'],
            'biodiversity-records' => ['plot_id' => $plot(), 'record_type' => 'cubierta', 'description' => 'Cubierta', 'record_date' => $date],
            'soil-analyses' => ['plot_id' => $plot(), 'analysis_date' => $date, 'laboratory' => 'Lab'],
            'planned-works' => ['category' => 'poda', 'title' => 'Poda', 'planned_date' => $date],
            'fertilization-plans' => ['plan_year' => now()->year],
            'harvest-declarations' => ['declaration_year' => now()->year, 'declaration_date' => $date],
            'harvest-byproducts' => ['date' => $date, 'byproduct_type' => 'pomace', 'quantity_kg' => 100, 'destination_type' => 'winery', 'destination_name' => 'Bodega'],
            'marketed-harvests' => ['harvest_id' => $harvest(), 'delivery_date' => $date, 'quantity_kg' => 100, 'destination_type' => 'own_winery'],
            'container-returns' => ['date' => $date, 'product_name' => 'Producto', 'container_type' => 'plastic', 'containers_quantity' => 1, 'collection_point' => 'Punto'],
            'plot-costs' => ['category' => 'labor', 'description' => 'Coste', 'amount' => 10, 'cost_date' => $date],
            'plot-environments' => ['plot_id' => $plot()],
            'subcontracting' => ['service_type' => 'harvesting', 'company_name' => 'Empresa', 'service_date' => $date],
            'water-concessions' => ['concession_type' => 'superficial', 'water_body' => 'Río', 'authority' => 'CH', 'max_volume_m3' => 100],
            'field-applicators' => ['name' => 'Aplicador', 'ropo_number' => 'ROPO-1'],
            'advisory-memberships' => ['advisor_name' => 'Asesor', 'license_number' => 'L-1', 'specialty' => array_key_first(AdvisoryMembership::SPECIALTIES)],
        };
    }

    /**
     * @param array<int, string> $tables
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function state(array $tables): array
    {
        $state = [];
        foreach ($tables as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $state;
    }
}
