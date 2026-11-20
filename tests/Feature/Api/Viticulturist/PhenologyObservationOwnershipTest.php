<?php

namespace Tests\Feature\Api\Viticulturist;

use App\Models\Campaign;
use App\Models\PhenologyObservation;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * S-11: `POST /api/v1/viticulturist/phenology` validaba `plot_planting_id` y
 * `campaign_id` solo con `exists:` (existencia global) y hacía `updateOrCreate`
 * sobre la clave única (plantación, campaña, evento) asignando el registro al
 * usuario autenticado: con la plantación y campaña de otro viticultor se
 * reescribía su observación y se la apropiaba.
 */
class PhenologyObservationOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/viticulturist/phenology';

    public function test_viticulturist_can_record_an_observation_on_own_planting_and_campaign(): void
    {
        $owner = $this->makeUser('viticulturist');
        $planting = $this->makePlanting($owner);
        $campaign = Campaign::factory()->forViticulturist($owner)->create();

        $this->api($owner)
            ->postJson(self::ENDPOINT, $this->payload($planting, $campaign))
            ->assertCreated();

        $this->assertDatabaseHas('phenology_observations', [
            'plot_planting_id' => $planting->id,
            'campaign_id' => $campaign->id,
            'viticulturist_id' => $owner->id,
        ]);
    }

    public function test_producer_can_record_an_observation_on_own_planting_and_campaign(): void
    {
        $producer = $this->makeUser('producer');
        $planting = $this->makePlanting($producer);
        $campaign = Campaign::factory()->forViticulturist($producer)->create();

        $this->api($producer)
            ->postJson(self::ENDPOINT, $this->payload($planting, $campaign))
            ->assertCreated();

        $this->assertDatabaseHas('phenology_observations', [
            'plot_planting_id' => $planting->id,
            'viticulturist_id' => $producer->id,
        ]);
    }

    public function test_cannot_overwrite_and_take_over_a_foreign_observation(): void
    {
        $victim = $this->makeUser('viticulturist');
        $planting = $this->makePlanting($victim);
        $campaign = Campaign::factory()->forViticulturist($victim)->create();
        $observation = PhenologyObservation::create([
            'plot_planting_id' => $planting->id,
            'campaign_id' => $campaign->id,
            'viticulturist_id' => $victim->id,
            'event' => 'flowering',
            'obs_date' => now()->subDays(3)->toDateString(),
            'notes' => 'NOTA-DE-LA-VICTIMA',
        ]);
        $attacker = $this->makeUser('viticulturist');

        $this->api($attacker)
            ->postJson(self::ENDPOINT, $this->payload($planting, $campaign, ['notes' => 'NOTA-DEL-ATACANTE']))
            ->assertNotFound();

        $fresh = $observation->fresh();
        $this->assertSame($victim->id, $fresh->viticulturist_id);
        $this->assertSame('NOTA-DE-LA-VICTIMA', $fresh->notes);
    }

    public function test_cannot_attach_an_observation_to_a_foreign_planting(): void
    {
        $foreignPlanting = $this->makePlanting($this->makeUser('viticulturist'));
        $attacker = $this->makeUser('viticulturist');
        Campaign::getOrCreateActiveForYear($attacker->id);

        $this->api($attacker)
            ->postJson(self::ENDPOINT, [
                'plot_planting_id' => $foreignPlanting->id,
                'event' => 'veraison',
                'obs_date' => now()->toDateString(),
            ])
            ->assertNotFound();

        $this->assertSame(0, PhenologyObservation::where('plot_planting_id', $foreignPlanting->id)->count());
    }

    public function test_cannot_use_a_foreign_campaign_on_an_own_planting(): void
    {
        $attacker = $this->makeUser('viticulturist');
        $ownPlanting = $this->makePlanting($attacker);
        $foreignCampaign = Campaign::factory()->forViticulturist($this->makeUser('viticulturist'))->create();

        $this->api($attacker)
            ->postJson(self::ENDPOINT, $this->payload($ownPlanting, $foreignCampaign))
            ->assertNotFound();

        $this->assertSame(0, PhenologyObservation::where('campaign_id', $foreignCampaign->id)->count());
    }

    private function makeUser(string $role): User
    {
        return User::factory()->{$role}()->create(['can_login' => true]);
    }

    private function makePlanting(User $owner): PlotPlanting
    {
        return PlotPlanting::factory()->create([
            'plot_id' => Plot::factory()->forViticulturist($owner)->create()->id,
        ]);
    }

    private function payload(PlotPlanting $planting, Campaign $campaign, array $overrides = []): array
    {
        return [
            'plot_planting_id' => $planting->id,
            'campaign_id' => $campaign->id,
            'event' => 'flowering',
            'obs_date' => now()->toDateString(),
            ...$overrides,
        ];
    }

    private function api(User $user): self
    {
        Sanctum::actingAs($user, ['*']);

        return $this;
    }
}
