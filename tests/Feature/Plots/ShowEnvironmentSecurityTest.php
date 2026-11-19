<?php

namespace Tests\Feature\Plots;

use App\Livewire\Plots\Show;
use App\Models\Campaign;
use App\Models\Plot;
use App\Models\PlotEnvironment;
use App\Models\User;
use App\Models\WineryViticulturist;
use Livewire\Exceptions\PublicPropertyNotFoundException;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

/**
 * Fase S-B / G-4: `env_campaign_id` es una propiedad pública de Livewire y
 * `saveEnvironment()` la usaba como clave de `updateOrCreate`, de modo que el
 * cliente podía escribir (o sobrescribir) el entorno de una campaña ajena.
 * Ahora la campaña se deriva en servidor y la propiedad ya no existe.
 */
class ShowEnvironmentSecurityTest extends ViticulturistTestCase
{
    public function test_saves_environment_in_own_active_campaign(): void
    {
        $v = $this->makeViticulturist();
        $plot = Plot::factory()->forViticulturist($v)->create();
        $own = Campaign::getOrCreateActiveForYear($v->id);
        $this->actingAs($v);

        Livewire::test(Show::class, ['plot' => $plot])
            ->set('env_slope_pct', '12.5')
            ->set('env_notes', 'Pendiente moderada')
            ->call('saveEnvironment')
            ->assertHasNoErrors();

        $env = PlotEnvironment::where('plot_id', $plot->id)->sole();
        $this->assertSame($own->id, $env->campaign_id);
        $this->assertSame($v->id, $env->viticulturist_id);
        $this->assertSame('Pendiente moderada', $env->notes);
    }

    public function test_updates_the_existing_environment_instead_of_duplicating_it(): void
    {
        $v = $this->makeViticulturist();
        $plot = Plot::factory()->forViticulturist($v)->create();
        $this->actingAs($v);

        $component = Livewire::test(Show::class, ['plot' => $plot])
            ->set('env_notes', 'Primera')
            ->call('saveEnvironment')
            ->set('env_notes', 'Segunda')
            ->call('saveEnvironment');

        $component->assertHasNoErrors();
        $this->assertSame('Segunda', PlotEnvironment::where('plot_id', $plot->id)->sole()->notes);
    }

    public function test_client_cannot_inject_a_campaign_id(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeOtherViticulturist();
        $plot = Plot::factory()->forViticulturist($attacker)->create();
        $foreignCampaign = Campaign::getOrCreateActiveForYear($victim->id);
        $this->actingAs($attacker);

        $this->expectException(PublicPropertyNotFoundException::class);

        try {
            Livewire::test(Show::class, ['plot' => $plot])
                ->set('env_campaign_id', (string) $foreignCampaign->id);
        } finally {
            $this->assertSame(0, PlotEnvironment::where('campaign_id', $foreignCampaign->id)->count());
        }
    }

    public function test_peer_saves_in_their_own_campaign_and_leaves_the_owner_environment_untouched(): void
    {
        [$owner, $peer] = $this->twoViticulturistsInTheSameWinery();
        $plot = Plot::factory()->forViticulturist($owner)->create();
        $ownerCampaign = Campaign::getOrCreateActiveForYear($owner->id);
        $ownerEnv = PlotEnvironment::create([
            'campaign_id' => $ownerCampaign->id,
            'plot_id' => $plot->id,
            'viticulturist_id' => $owner->id,
            'notes' => 'Dato original del propietario',
        ]);
        $this->actingAs($peer);

        Livewire::test(Show::class, ['plot' => $plot])
            ->set('env_notes', 'Anotación del compañero')
            ->call('saveEnvironment')
            ->assertHasNoErrors();

        $ownerEnv->refresh();
        $this->assertSame($owner->id, $ownerEnv->viticulturist_id);
        $this->assertSame($ownerCampaign->id, $ownerEnv->campaign_id);
        $this->assertSame('Dato original del propietario', $ownerEnv->notes);

        $peerEnv = PlotEnvironment::where('viticulturist_id', $peer->id)->sole();
        $this->assertNotSame($ownerCampaign->id, $peerEnv->campaign_id);
    }

    /** @return array{0: User, 1: User} */
    private function twoViticulturistsInTheSameWinery(): array
    {
        $winery = User::factory()->create(['role' => 'winery']);
        $pair = [];

        foreach ([1, 2] as $_) {
            $v = User::factory()->create([
                'role' => 'viticulturist',
                'email_verified_at' => now(),
                'is_beta_user' => true,
                'can_login' => true,
            ]);
            WineryViticulturist::create([
                'winery_id' => $winery->id,
                'viticulturist_id' => $v->id,
                'source' => WineryViticulturist::SOURCE_OWN,
                'assigned_by' => $winery->id,
            ]);
            $pair[] = $v;
        }

        return $pair;
    }
}
