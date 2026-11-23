<?php

namespace Tests\Feature\Winery\Harvest;

use App\Livewire\Viticulturist\Campaign\Create as FieldCampaignCreate;
use App\Livewire\Winery\Harvest\Campaigns\Edit;
use App\Models\Campaign;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * Contrato funcional de las campañas de vendimia (Winery\Harvest\Campaigns\*), decisión A autorizada
 * expresamente por el propietario el 2026-11-23 (SEG-CAMPAÑAS):
 *
 * - El Productor sin plan, o con la beta caducada, accede a las mismas operaciones que el Productor con plan
 *   (listar, crear y editar), entre por winery.campaigns.* o por producer.winery-campaigns.*, sujeto a rol,
 *   propiedad y bloqueo de la campaña. Ninguna de las dos familias le redirige a /subscription.
 * - Bodega conserva sus permisos: winery.campaigns.* con o sin plan; producer.winery-campaigns.* sigue siendo 403.
 * - No se extrapola: el resto de módulos de pago del Productor conserva require.ability:financial_stats.
 * - Las campañas de campo (producer.campaign.*) son otro módulo, aunque compartan la tabla `campaigns`.
 */
class CampaignAccessByPlanTest extends ProducerTestCase
{
    private const FAMILIES = [
        'winery' => 'winery.campaigns',
        'producer' => 'producer.winery-campaigns',
        'field' => 'producer.campaign',
    ];

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}> rol, plan, familia, operación, resultado
     */
    public static function accessMatrix(): array
    {
        $rows = [];

        foreach (['index', 'create', 'edit'] as $operation) {
            foreach (['beta', 'subscribed', 'free', 'expired'] as $plan) {
                foreach (['winery', 'producer'] as $family) {
                    $rows["productor {$plan} · {$family}.* · {$operation}"] = ['producer', $plan, $family, $operation, '200'];
                }
            }

            foreach (['beta', 'free'] as $plan) {
                $rows["bodega {$plan} · winery.* · {$operation}"] = ['winery', $plan, 'winery', $operation, '200'];
                $rows["bodega {$plan} · producer.* · {$operation}"] = ['winery', $plan, 'producer', $operation, '403'];
            }

            foreach (['viticulturist', 'supervisor'] as $role) {
                foreach (['winery', 'producer'] as $family) {
                    $rows["{$role} · {$family}.* · {$operation}"] = [$role, 'beta', $family, $operation, '403'];
                }
            }
        }

        return $rows;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> rol, plan y familia por la que abre el formulario
     */
    public static function savers(): array
    {
        return [
            'productor con plan · producer.*' => ['producer', 'beta', 'producer'],
            'productor con plan · winery.*' => ['producer', 'beta', 'winery'],
            'productor suscrito · producer.*' => ['producer', 'subscribed', 'producer'],
            'productor sin plan · producer.*' => ['producer', 'free', 'producer'],
            'productor sin plan · winery.*' => ['producer', 'free', 'winery'],
            'productor con beta caducada · producer.*' => ['producer', 'expired', 'producer'],
            'productor con beta caducada · winery.*' => ['producer', 'expired', 'winery'],
            'bodega con plan · winery.*' => ['winery', 'beta', 'winery'],
            'bodega sin plan · winery.*' => ['winery', 'free', 'winery'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}> plan y familia
     */
    public static function producerEntries(): array
    {
        $rows = [];

        foreach (['beta', 'free', 'expired'] as $plan) {
            foreach (['winery', 'producer'] as $family) {
                $rows["productor {$plan} · {$family}.*"] = [$plan, $family];
            }
        }

        return $rows;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paidModules(): array
    {
        return [
            'notificaciones (mismo grupo que las campañas antes de separarlas)' => ['producer.notifications.index'],
            'vinos (bodega)' => ['producer.wines.index'],
            'costes de producción (bodega)' => ['producer.production-costs.index'],
            'facturas' => ['producer.invoices.index'],
        ];
    }

    #[DataProvider('accessMatrix')]
    public function test_access_by_role_plan_and_route_family(string $role, string $plan, string $family, string $operation, string $expected): void
    {
        $user = $this->userOn($role, $plan);
        $url = $this->urlFor($family, $operation, $this->campaignOf($user));
        $campaigns = Campaign::count();

        $this->assertSame($expected, $this->outcome($user, $url));
        $this->assertSame($campaigns, Campaign::count());
    }

    public function test_guests_are_sent_to_login_and_nothing_is_stored(): void
    {
        $campaign = $this->campaignOf($this->userOn('producer', 'beta'));
        $login = parse_url(route('login'), PHP_URL_PATH);

        foreach (['winery', 'producer'] as $family) {
            foreach (['index', 'create', 'edit'] as $operation) {
                $this->assertSame('redirige a '.$login, $this->guestOutcome($this->urlFor($family, $operation, $campaign)));
            }
        }

        $this->assertSame(1, Campaign::count());
    }

    #[DataProvider('savers')]
    public function test_creating_through_the_livewire_endpoint_stores_the_campaign_and_returns_to_the_list(string $role, string $plan, string $family): void
    {
        $user = $this->userOn($role, $plan);

        $response = $this->livewireSave($user, route(self::FAMILIES[$family].'.create'), 'create', [
            'name' => 'Vendimia 2031', 'year' => '2031', 'start_date' => '2031-08-01', 'end_date' => '2031-11-30',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('campaigns', ['viticulturist_id' => $user->id, 'year' => 2031, 'name' => 'Vendimia 2031']);
        $this->assertReturnsToTheListOfTheRole($user, $response);
    }

    #[DataProvider('savers')]
    public function test_editing_through_the_livewire_endpoint_stores_the_changes_and_returns_to_the_list(string $role, string $plan, string $family): void
    {
        $user = $this->userOn($role, $plan);
        $campaign = $this->campaignOf($user);

        $response = $this->livewireSave($user, route(self::FAMILIES[$family].'.edit', $campaign), 'edit', ['name' => 'Renombrada']);

        $response->assertOk();
        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id, 'viticulturist_id' => $user->id, 'name' => 'Renombrada']);
        $this->assertReturnsToTheListOfTheRole($user, $response);
    }

    #[DataProvider('producerEntries')]
    public function test_the_list_actions_work_on_own_campaigns_and_never_touch_those_of_other_owners(string $plan, string $family): void
    {
        $owner = $this->userOn('producer', $plan);
        $mine = $this->campaignOf($owner, ['active' => true]);
        $foreign = $this->campaignOf($this->userOn('producer', 'beta'), ['year' => 2021, 'active' => true]);
        $index = route(self::FAMILIES[$family].'.index');

        $this->livewireCall($owner, $index, 'index', 'toggleActive', [$foreign->id])->assertNotFound();
        $this->livewireCall($owner, $index, 'index', 'delete', [$foreign->id])->assertNotFound();
        $this->assertDatabaseHas('campaigns', ['id' => $foreign->id, 'active' => true]);

        $this->livewireCall($owner, $index, 'index', 'toggleActive', [$mine->id])->assertOk();
        $this->assertDatabaseHas('campaigns', ['id' => $mine->id, 'active' => false]);

        $this->livewireCall($owner, $index, 'index', 'delete', [$mine->id])->assertOk();
        $this->assertDatabaseMissing('campaigns', ['id' => $mine->id]);
    }

    #[DataProvider('producerEntries')]
    public function test_another_owner_cannot_open_or_edit_the_campaign_and_it_is_left_untouched(string $plan, string $family): void
    {
        $campaign = $this->campaignOf($this->userOn('producer', 'beta'));
        $intruder = $this->userOn('producer', $plan);

        $this->assertSame('403', $this->outcome($intruder, $this->urlFor($family, 'edit', $campaign)));
        Livewire::actingAs($intruder)->test(Edit::class, ['campaign' => $campaign])->assertForbidden();

        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id, 'name' => 'Vendimia 2022']);
    }

    #[DataProvider('producerEntries')]
    public function test_a_locked_campaign_cannot_be_opened_for_editing_and_it_is_left_untouched(string $plan, string $family): void
    {
        $owner = $this->userOn('producer', $plan);
        $campaign = $this->campaignOf($owner, ['locked_at' => now()]);

        $this->assertSame('403', $this->outcome($owner, $this->urlFor($family, 'edit', $campaign)));
        Livewire::actingAs($owner)->test(Edit::class, ['campaign' => $campaign])->assertForbidden();

        $this->assertDatabaseHas('campaigns', ['id' => $campaign->id, 'name' => 'Vendimia 2022']);
    }

    #[DataProvider('paidModules')]
    public function test_a_producer_without_plan_is_still_sent_to_subscription_by_the_paid_modules(string $routeName): void
    {
        $subscription = 'redirige a '.parse_url(route('subscription.manage'), PHP_URL_PATH);

        $this->assertSame($subscription, $this->outcome($this->userOn('producer', 'free'), route($routeName)));
        $this->assertSame($subscription, $this->outcome($this->userOn('producer', 'expired'), route($routeName)));
        $this->assertSame('200', $this->outcome($this->userOn('producer', 'beta'), route($routeName)));
    }

    public function test_harvest_campaign_routes_keep_the_role_gate_and_carry_no_plan_gate(): void
    {
        foreach (['index', 'create', 'edit'] as $operation) {
            $producer = $this->middlewareOf("producer.winery-campaigns.{$operation}");
            $this->assertContains('role:producer', $producer);
            $this->assertNotContains('require.ability:financial_stats', $producer);

            $winery = $this->middlewareOf("winery.campaigns.{$operation}");
            $this->assertContains('role:winery,producer', $winery);
            $this->assertSame([], array_filter($winery, fn ($m) => is_string($m) && (str_starts_with($m, 'require.ability:') || str_starts_with($m, 'winery.ability:'))));
        }

        $this->assertContains('require.ability:financial_stats', $this->middlewareOf('producer.notifications.index'));
    }

    public function test_field_campaigns_and_harvest_campaigns_stay_separate_modules(): void
    {
        $harvest = Route::getRoutes()->getByName('winery.campaigns.index')?->getActionName();

        $this->assertSame($harvest, Route::getRoutes()->getByName('producer.winery-campaigns.index')?->getActionName());
        $this->assertNotSame($harvest, Route::getRoutes()->getByName('producer.campaign.index')?->getActionName());
    }

    public function test_a_producer_without_plan_keeps_managing_field_campaigns_in_their_own_module(): void
    {
        $user = $this->userOn('producer', 'free');
        $campaign = $this->campaignOf($user);

        foreach (['index', 'create', 'edit'] as $operation) {
            $this->assertSame('200', $this->outcome($user, $this->urlFor('field', $operation, $campaign)));
        }

        Livewire::actingAs($user)->test(FieldCampaignCreate::class)
            ->set('name', 'Campaña 2030')
            ->set('year', '2030')
            ->set('start_date', '2030-01-01')
            ->set('end_date', '2030-12-31')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('producer.campaign.index'));
    }

    public function test_the_campaign_policy_decides_by_role_and_never_by_plan(): void
    {
        foreach (['beta', 'free', 'expired'] as $plan) {
            $this->assertTrue($this->userOn('producer', $plan)->can('create', Campaign::class));
        }
    }

    private function userOn(string $role, string $plan): User
    {
        $attributes = ['role' => $role, 'email_verified_at' => now(), 'is_beta_user' => false, 'beta_ends_at' => null];

        $attributes = match ($plan) {
            'beta' => ['is_beta_user' => true, 'beta_ends_at' => now()->addYear()] + $attributes,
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

    private function urlFor(string $family, string $operation, Campaign $campaign): string
    {
        return route(self::FAMILIES[$family].'.'.$operation, $operation === 'edit' ? [$campaign] : []);
    }

    /**
     * @return array<int, mixed>
     */
    private function middlewareOf(string $routeName): array
    {
        $route = Route::getRoutes()->getByName($routeName);
        $this->assertNotNull($route, "La ruta {$routeName} no existe.");

        return $route->gatherMiddleware();
    }

    private function outcome(User $user, string $url): string
    {
        return $this->describe($this->actingAs($user)->get($url));
    }

    private function guestOutcome(string $url): string
    {
        $this->app['auth']->forgetGuards();

        return $this->describe($this->get($url));
    }

    private function describe(TestResponse $response): string
    {
        return $response->isRedirect()
            ? 'redirige a '.parse_url((string) $response->headers->get('Location'), PHP_URL_PATH)
            : (string) $response->getStatusCode();
    }

    /**
     * @param array<string, string> $updates
     */
    private function livewireSave(User $user, string $formUrl, string $operation, array $updates): TestResponse
    {
        return $this->livewireCall($user, $formUrl, $operation, 'save', [], $updates);
    }

    /**
     * Llama a una acción por el endpoint real de Livewire, con el snapshot de la página que el usuario abre.
     *
     * @param array<int, mixed>     $params
     * @param array<string, string> $updates
     */
    private function livewireCall(User $user, string $pageUrl, string $component, string $method, array $params = [], array $updates = []): TestResponse
    {
        $page = $this->actingAs($user)->get($pageUrl)->assertOk();

        preg_match_all('/wire:snapshot="([^"]*)"/', $page->getContent(), $matches);
        $snapshots = array_map(fn (string $raw) => html_entity_decode($raw, ENT_QUOTES), $matches[1]);
        $name = $component === 'index' ? 'harvest.campaigns' : "campaigns.{$component}";
        $snapshot = collect($snapshots)->first(
            fn (string $json) => str_ends_with((string) json_decode($json, true)['memo']['name'], $name)
        );
        $this->assertNotNull($snapshot, "La página {$pageUrl} no trae el componente {$component}.");

        return $this->actingAs($user)->withHeaders(['X-Livewire' => 'true'])->postJson(
            '/'.ltrim(app(HandleRequests::class)->getUpdateUri(), '/'),
            ['components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => [['path' => '', 'method' => $method, 'params' => $params]]]]]
        );
    }

    private function assertReturnsToTheListOfTheRole(User $user, TestResponse $response): void
    {
        $expected = $user->isProducer() ? route('producer.winery-campaigns.index') : route('winery.campaigns.index');
        $redirect = $response->json('components.0.effects.redirect');

        $this->assertSame($expected, $redirect);
        $this->actingAs($user)->get($redirect)->assertOk();
    }
}
