<?php

namespace Tests\Feature\Winery\Harvest;

use App\Livewire\Winery\Harvest\Campaigns\Create;
use App\Livewire\Winery\Harvest\Campaigns\Edit;
use App\Models\Campaign;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * Las campañas de vendimia comparten componentes entre Bodega y Productor, pero el Productor las nombra
 * producer.winery-campaigns.* (producer.campaigns.* no existe: ya son las campañas de campo). Tras guardar,
 * cada rol debe volver a su listado, entre por la URL que entre.
 */
class CampaignSaveRedirectTest extends ProducerTestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}> rol, prefijo de la URL de entrada y listado esperado
     */
    public static function entries(): array
    {
        return [
            'bodega por winery.*' => ['winery', 'winery.campaigns', 'winery.campaigns.index'],
            'productor por producer.*' => ['producer', 'producer.winery-campaigns', 'producer.winery-campaigns.index'],
            'productor por winery.*' => ['producer', 'winery.campaigns', 'producer.winery-campaigns.index'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function roles(): array
    {
        return ['bodega' => ['winery'], 'productor' => ['producer']];
    }

    #[DataProvider('entries')]
    public function test_creating_saves_the_campaign_and_returns_to_the_list_of_the_role(string $role, string $entry, string $expectedIndex): void
    {
        $owner = $this->ownerWithRole($role);

        $this->actingAs($owner)->get(route("{$entry}.create"))->assertOk();

        $component = Livewire::actingAs($owner)->test(Create::class)
            ->set('name', 'Vendimia 2023')
            ->set('year', '2023')
            ->set('start_date', '2023-08-01')
            ->set('end_date', '2023-11-30')
            ->set('description', 'Primera campaña')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', type: 'success', message: 'Campaña 2023 creada correctamente.');

        $this->assertSame('Campaña 2023 creada correctamente.', session('message'));
        $this->assertSame(1, Campaign::count());
        $this->assertDatabaseHas('campaigns', [
            'viticulturist_id' => $owner->id,
            'name' => 'Vendimia 2023',
            'year' => 2023,
            'description' => 'Primera campaña',
            'active' => true,
        ]);

        $component->assertRedirect(route($expectedIndex));
        $this->actingAs($owner)->get($component->effects['redirect'])->assertOk();
    }

    #[DataProvider('entries')]
    public function test_editing_saves_the_changes_and_returns_to_the_list_of_the_role(string $role, string $entry, string $expectedIndex): void
    {
        $owner = $this->ownerWithRole($role);
        $campaign = $this->campaignOf($owner);

        $this->actingAs($owner)->get(route("{$entry}.edit", $campaign))->assertOk();

        $component = Livewire::actingAs($owner)->test(Edit::class, ['campaign' => $campaign])
            ->set('name', 'Vendimia revisada')
            ->set('description', 'Revisada')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', type: 'success', message: 'Campaña 2022 actualizada correctamente.');

        $this->assertSame('Campaña 2022 actualizada correctamente.', session('message'));
        $this->assertDatabaseHas('campaigns', [
            'id' => $campaign->id,
            'viticulturist_id' => $owner->id,
            'name' => 'Vendimia revisada',
            'description' => 'Revisada',
        ]);

        $component->assertRedirect(route($expectedIndex));
        $this->actingAs($owner)->get($component->effects['redirect'])->assertOk();
    }

    #[DataProvider('roles')]
    public function test_another_owner_cannot_edit_the_campaign_and_it_is_left_untouched(string $role): void
    {
        $campaign = $this->campaignOf($this->ownerWithRole($role));

        Livewire::actingAs($this->ownerWithRole($role))
            ->test(Edit::class, ['campaign' => $campaign])
            ->assertForbidden();

        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id, 'name' => 'Vendimia 2022']);
    }

    #[DataProvider('roles')]
    public function test_a_locked_campaign_cannot_be_edited(string $role): void
    {
        $owner = $this->ownerWithRole($role);
        $campaign = $this->campaignOf($owner, ['locked_at' => now()]);

        Livewire::actingAs($owner)->test(Edit::class, ['campaign' => $campaign])->assertForbidden();

        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id, 'name' => 'Vendimia 2022']);
    }

    public function test_a_viticulturist_cannot_open_the_campaign_forms_of_either_role(): void
    {
        $viticulturist = $this->makeViticulturist();

        foreach (['winery.campaigns.create', 'producer.winery-campaigns.create'] as $route) {
            $this->actingAs($viticulturist)->get(route($route))->assertForbidden();
        }
    }

    public function test_a_winery_cannot_open_the_producer_campaign_routes(): void
    {
        $winery = $this->makeWinery();
        $campaign = $this->campaignOf($winery);

        foreach ([route('producer.winery-campaigns.create'), route('producer.winery-campaigns.edit', $campaign)] as $url) {
            $this->actingAs($winery)->get($url)->assertForbidden();
        }
    }

    private function ownerWithRole(string $role): User
    {
        return $role === 'producer' ? $this->makeProducer() : $this->makeWinery();
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function campaignOf(User $owner, array $attributes = []): Campaign
    {
        return Campaign::factory()->forViticulturist($owner)->create($attributes + [
            'name' => 'Vendimia 2022',
            'year' => 2022,
            'locked_at' => null,
        ]);
    }
}
