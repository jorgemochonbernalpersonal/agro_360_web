<?php

namespace Tests\Feature\View;

use App\Livewire\Producer\Meteorology\Index as Meteorology;
use App\Livewire\Supervisor\Requests\Index as SupervisorRequests;
use App\Livewire\Viticulturist\Campaign\Show as CampaignDetail;
use App\Livewire\Viticulturist\CampaignSign\Index as CampaignSign;
use App\Livewire\Viticulturist\CommercialAuthorizations\Index as CommercialAuthorizations;
use App\Livewire\Viticulturist\CueExports\Index as CueExports;
use App\Livewire\Viticulturist\Exploitations\Index as Exploitations;
use App\Livewire\Viticulturist\Harvests\Show as HarvestSummary;
use App\Livewire\Viticulturist\Pac\Declarations\Show as PacDeclarationDetail;
use App\Livewire\Winery\Cellar\Containers\Map as ContainerMap;
use App\Livewire\Winery\Cellar\Containers\Show as ContainerDetail;
use App\Livewire\Winery\Wines\Timeline as WineTimeline;
use App\Models\Campaign;
use App\Models\Container;
use App\Models\GrapeVariety;
use App\Models\PacDeclaration;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\User;
use App\Models\Wine;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;
use Tests\ReadsPageHeader;

/**
 * La cabecera de página (x-agro.page-header) pinta el título, la descripción si la hay y las acciones
 * del slot «actions». Solo tiene esas tres entradas: cualquier otro atributo y el cuerpo de la
 * etiqueta se descartan sin avisar.
 *
 * Antes, `:subtitle` dejaba cuatro pantallas sin su texto descriptivo y `:back` / `:back-url` dejaban
 * dos páginas de detalle sin botón «Volver». Los destinos se escriben aquí con el prefijo del rol
 * (viticulturist., winery., producer.) y no con roleRoute(), para no comprobar el código bajo
 * prueba con él mismo.
 */
class PageHeaderRenderingTest extends ProducerTestCase
{
    use ReadsPageHeader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('es');
    }

    public function test_it_shows_the_title_as_the_page_heading_and_the_description_below_it(): void
    {
        $header = $this->pageHeader((string) $this->blade('<x-agro.page-header title="Fincas" description="Todas tus fincas" />'));

        $this->assertSame('Fincas', $header['title']);
        $this->assertSame('Todas tus fincas', $header['description']);
        $this->assertNull($header['actions']);
        $this->assertTrue($header['wraps'], 'La cabecera debe partirse en varias líneas en las pantallas estrechas.');
    }

    public function test_without_a_description_there_is_no_subheading(): void
    {
        $header = $this->pageHeader((string) $this->blade('<x-agro.page-header title="Fincas" />'));

        $this->assertSame('Fincas', $header['title']);
        $this->assertNull($header['description']);
    }

    public function test_the_actions_slot_is_shown_in_the_header(): void
    {
        $header = $this->pageHeader((string) $this->blade(
            '<x-agro.page-header title="Fincas"><x-slot:actions><a href="/nueva">Nueva finca</a><button type="button">Exportar</button></x-slot:actions></x-agro.page-header>'
        ));

        $this->assertSame([['text' => 'Nueva finca', 'href' => '/nueva'], ['text' => 'Exportar', 'href' => null]], $header['actions']);
    }

    public function test_the_actions_slot_can_depend_on_a_condition(): void
    {
        $template = <<<'BLADE'
            <x-agro.page-header title="Mensajes">
                @if ($unread > 0)
                    <x-slot:actions>
                        <button type="button">Marcar como leído</button>
                    </x-slot:actions>
                @endif
            </x-agro.page-header>
            BLADE;

        $this->assertSame([['text' => 'Marcar como leído', 'href' => null]], $this->pageHeader((string) $this->blade($template, ['unread' => 3]))['actions']);
        $this->assertNull($this->pageHeader((string) $this->blade($template, ['unread' => 0]))['actions']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function attributesThatAreNotProps(): array
    {
        return [
            'icon' => ['icon="beaker"'],
            'icon-color' => ['icon-color="from-agro-500 to-agro-700"'],
            'subtitle' => ['subtitle="Otro texto"'],
            'back' => ['back="/atras"'],
            'back-url' => ['back-url="/atras"'],
            'class' => ['class="mb-2"'],
        ];
    }

    /**
     * Documenta por qué existe el guardarraíl estático: estos atributos no cambian nada de lo que se ve.
     * Si el componente empieza a pintar alguno, hay que actualizar esta prueba y PageHeaderContractTest.
     */
    #[DataProvider('attributesThatAreNotProps')]
    public function test_an_attribute_that_is_not_a_prop_changes_nothing_on_screen(string $attribute): void
    {
        $plain = (string) $this->blade('<x-agro.page-header title="Fincas" description="Todas tus fincas" />');
        $withAttribute = (string) $this->blade("<x-agro.page-header title=\"Fincas\" description=\"Todas tus fincas\" {$attribute} />");

        $this->assertSame($plain, $withAttribute);
    }

    public function test_the_body_of_the_tag_is_not_rendered(): void
    {
        $plain = (string) $this->blade('<x-agro.page-header title="Fincas" />');
        $withBody = (string) $this->blade('<x-agro.page-header title="Fincas"><a href="/nueva">Nueva finca</a></x-agro.page-header>');

        $this->assertSame($plain, $withBody);
        $this->assertStringNotContainsString('Nueva finca', $withBody);
    }

    /**
     * Los dos roles que consumen estas vistas: página, acción de la cabecera, su etiqueta, título y descripción.
     *
     * @return iterable<string, array{0: string, 1: class-string, 2: string|null, 3: string|null, 4: string, 5: string}>
     */
    public static function pagesWithADescription(): iterable
    {
        $pages = [
            'firma y cierre de campaña' => [CampaignSign::class, null, null, 'Firma y Cierre de Campaña', 'Validación intermedia y cierre definitivo del cuaderno de campo'],
            'autorizaciones comerciales' => [CommercialAuthorizations::class, 'commercial-authorizations.create', 'Nueva Autorización', 'Autorizaciones Comerciales', 'DO, certificaciones ecológicas, derechos de plantación y replantación'],
            'exportaciones CUE' => [CueExports::class, 'cue-exports.create', 'Nueva Exportación', 'Exportaciones CUE / SIEX', 'Historial de envíos del Cuaderno de Explotación Único al MAPA'],
            'explotación agraria' => [Exploitations::class, 'exploitations.create', 'Nueva Explotación', 'Explotación Agraria (SIEX/REA)', 'Registro oficial de la explotación y declaración de gestión de cultivos (DGC)'],
        ];

        foreach (['viticultor' => 'viticulturist', 'productor' => 'producer'] as $roleName => $role) {
            foreach ($pages as $pageName => $page) {
                yield "{$roleName} · {$pageName}" => [$role, ...$page];
            }
        }
    }

    /**
     * @param class-string $component
     */
    #[DataProvider('pagesWithADescription')]
    public function test_the_description_is_shown_under_the_title(string $role, string $component, ?string $actionRoute, ?string $actionLabel, string $title, string $description): void
    {
        $this->actingAs($this->userWithRole($role));

        $header = $this->pageHeader(Livewire::test($component)->html());

        $this->assertSame($title, $header['title']);
        $this->assertSame($description, $header['description']);

        if ($actionRoute === null) {
            $this->assertNull($header['actions']);
        } else {
            $this->assertHeaderHasAction($header, $actionLabel, route("{$role}.{$actionRoute}"));
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function roles(): array
    {
        return [
            'viticultor' => ['viticulturist'],
            'productor' => ['producer'],
        ];
    }

    #[DataProvider('roles')]
    public function test_the_harvest_summary_goes_back_to_the_harvests_of_the_role(string $role): void
    {
        $user = $this->userWithRole($role);
        $planting = $this->makePlanting($user);
        $this->actingAs($user);

        $header = $this->pageHeader(Livewire::test(HarvestSummary::class, ['planting' => $planting])->html());

        $this->assertSame('Tempranillo · '.now()->year, $header['title']);
        $this->assertSame('Parcela: Parcela Cabecera · 2.00 ha', $header['description']);
        $this->assertSame([['text' => 'Volver', 'href' => route("{$role}.harvests.index")]], $header['actions']);
    }

    #[DataProvider('roles')]
    public function test_the_pac_declaration_keeps_its_actions_and_goes_back_to_the_declarations_of_the_role(string $role): void
    {
        $user = $this->userWithRole($role);
        $declaration = PacDeclaration::create([
            'viticulturist_id' => $user->id,
            'year' => 2025,
            'status' => 'draft',
            'total_declared_area' => 0,
            'total_eligible_area' => 0,
        ]);
        $this->actingAs($user);

        $header = $this->pageHeader(Livewire::test(PacDeclarationDetail::class, ['declaration' => $declaration])->html());

        $this->assertSame('Declaración PAC 2025', $header['title']);
        $this->assertSame('Solicitud Única — Borrador', $header['description']);
        $this->assertSame([
            ['text' => 'Editar', 'href' => route("{$role}.pac.declarations.edit", $declaration)],
            ['text' => 'Presentar declaración', 'href' => null],
            ['text' => 'PDF', 'href' => route("{$role}.pac.declarations.pdf", $declaration)],
            ['text' => 'Volver', 'href' => route("{$role}.pac.declarations.index")],
        ], $header['actions']);
    }

    /**
     * Control: este detalle ya pintaba «Volver» dentro de «actions» y no debe cambiar.
     */
    #[DataProvider('roles')]
    public function test_the_campaign_detail_goes_back_to_the_campaigns_of_the_role(string $role): void
    {
        $user = $this->userWithRole($role);
        $campaign = Campaign::factory()->forViticulturist($user)->create(['name' => 'Campaña de cabecera', 'year' => 2024]);
        $this->actingAs($user);

        $header = $this->pageHeader(Livewire::test(CampaignDetail::class, ['campaign' => $campaign])->html());

        $this->assertSame('Campaña de cabecera', $header['title']);
        $this->assertSame('Campaña del año 2024', $header['description']);
        $this->assertHeaderHasAction($header, 'Volver', route("{$role}.campaign.index"));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function wineryRoles(): array
    {
        return [
            'bodega' => ['winery'],
            'productor' => ['producer'],
        ];
    }

    /**
     * Control: este detalle ya pintaba «Editar» y «Volver» dentro de «actions» y no debe cambiar.
     */
    #[DataProvider('wineryRoles')]
    public function test_the_container_detail_keeps_its_edit_and_back_buttons(string $role): void
    {
        $user = $this->userWithRole($role);
        $container = Container::factory()->create(['user_id' => $user->id, 'name' => 'Depósito de cabecera']);
        $this->actingAs($user);

        $header = $this->pageHeader(Livewire::test(ContainerDetail::class, ['container' => $container])->html());

        $this->assertSame('Depósito de cabecera', $header['title']);
        $this->assertHeaderHasAction($header, 'Editar', route("{$role}.containers.edit", $container));
        $this->assertHeaderHasAction($header, 'Volver', route("{$role}.containers.index"));
    }

    /**
     * Antes, «Ver lista» y la acción de crear eran el cuerpo de la etiqueta y page-header no lo pinta.
     * Cada fila: página, acciones que debe mostrar (etiqueta, ruta sin el prefijo del rol).
     *
     * @return iterable<string, array{0: string, 1: class-string, 2: string, 3: list<array{0: string, 1: string}>}>
     */
    public static function listingsWithAListAndACreateAction(): iterable
    {
        $pages = [
            'mapa de depósitos' => [ContainerMap::class, 'Mapa de Bodega', [['Ver lista', 'containers.index'], ['Nuevo depósito', 'containers.create']]],
            'cronología de vinos' => [WineTimeline::class, 'Línea de tiempo de vinos', [['Ver lista', 'wines.index'], ['Nuevo vino', 'wines.create']]],
        ];

        foreach (['bodega' => 'winery', 'productor' => 'producer'] as $roleName => $role) {
            foreach ($pages as $pageName => [$component, $title, $actions]) {
                yield "{$roleName} · {$pageName}" => [$role, $component, $title, $actions];
            }
        }
    }

    /**
     * @param class-string                      $component
     * @param list<array{0: string, 1: string}> $actions
     */
    #[DataProvider('listingsWithAListAndACreateAction')]
    public function test_the_header_links_to_the_list_and_to_the_creation_form_of_the_role(string $role, string $component, string $title, array $actions): void
    {
        $user = $this->userWithRole($role);
        $this->createContentFor($component, $user);
        $this->actingAs($user);

        $header = $this->pageHeader(Livewire::test($component)->html());

        $this->assertSame($title, $header['title']);
        $this->assertSame($this->expectedActions($role, $actions), $header['actions']);
    }

    /**
     * @param class-string                      $component
     * @param list<array{0: string, 1: string}> $actions
     */
    #[DataProvider('listingsWithAListAndACreateAction')]
    public function test_the_header_actions_do_not_depend_on_having_content(string $role, string $component, string $title, array $actions): void
    {
        $this->actingAs($this->userWithRole($role));

        $header = $this->pageHeader(Livewire::test($component)->html());

        $this->assertSame($this->expectedActions($role, $actions), $header['actions']);
    }

    #[DataProvider('wineryRoles')]
    public function test_the_empty_container_map_keeps_its_message_and_offers_a_single_way_to_create(string $role): void
    {
        $this->actingAs($this->userWithRole($role));
        $create = route("{$role}.containers.create");

        $map = Livewire::test(ContainerMap::class)
            ->assertSee('No hay depósitos')
            ->assertSee('No se encontraron depósitos con los filtros actuales.');
        $html = $map->html();

        $this->assertHeaderHasAction($this->pageHeader($html), 'Nuevo depósito', $create);
        $this->assertSame(1, substr_count($html, 'href="'.$create.'"'), 'La acción de crear debe aparecer una sola vez.');
        $this->assertStringNotContainsString('Crear depósito', $html);
    }

    #[DataProvider('wineryRoles')]
    public function test_the_container_map_without_matches_for_the_filters_keeps_the_header_actions(string $role): void
    {
        $user = $this->userWithRole($role);
        Container::factory()->create(['user_id' => $user->id, 'name' => 'Depósito del mapa']);
        $this->actingAs($user);

        $map = Livewire::test(ContainerMap::class)->set('search', 'sin coincidencias')->assertSee('No hay depósitos');
        $html = $map->html();

        $this->assertHeaderHasAction($this->pageHeader($html), 'Nuevo depósito', route("{$role}.containers.create"));
        $this->assertSame(1, substr_count($html, 'href="'.route("{$role}.containers.create").'"'));
    }

    #[DataProvider('wineryRoles')]
    public function test_the_container_map_with_containers_keeps_the_edit_link_of_every_card(string $role): void
    {
        $user = $this->userWithRole($role);
        $containers = Container::factory()->count(2)->create(['user_id' => $user->id]);
        $this->actingAs($user);

        $html = Livewire::test(ContainerMap::class)->html();

        foreach ($containers as $container) {
            $this->assertSame(1, substr_count($html, 'href="'.route("{$role}.containers.edit", $container).'"'), "Falta el enlace para editar el depósito {$container->id}.");
        }
        $this->assertSame(1, substr_count($html, 'href="'.route("{$role}.containers.create").'"'));
    }

    /**
     * Las etiquetas de estas acciones salen de lang/*.json: sin clave, el idioma cae al texto en español.
     *
     * @return array<string, array{0: string}>
     */
    public static function locales(): array
    {
        return array_combine(['es', 'en', 'ca', 'eu', 'gl'], array_map(fn (string $locale) => [$locale], ['es', 'en', 'ca', 'eu', 'gl']));
    }

    #[DataProvider('locales')]
    public function test_the_header_actions_of_the_container_map_and_the_wine_timeline_are_translated(string $locale): void
    {
        $translations = json_decode((string) file_get_contents(lang_path("{$locale}.json")), true);
        $texts = ['Ver lista', 'Nuevo depósito', 'Nuevo vino'];

        $this->assertSame([], array_values(array_diff($texts, array_keys($translations))), "Faltan claves en {$locale}.json.");

        $this->actingAs($this->userWithRole('winery'));
        $this->app->setLocale($locale);
        $labels = fn (string $component): array => array_column($this->pageHeader(Livewire::test($component)->html())['actions'] ?? [], 'text');

        $this->assertSame([$translations['Ver lista'], $translations['Nuevo depósito']], $labels(ContainerMap::class));
        $this->assertSame([$translations['Ver lista'], $translations['Nuevo vino']], $labels(WineTimeline::class));
    }

    /**
     * @param class-string $component
     */
    #[DataProvider('listingsWithAListAndACreateAction')]
    public function test_the_whole_page_shows_the_header_actions_to_its_role(string $role, string $component, string $title, array $actions): void
    {
        $user = $this->userWithRole($role, withFullPlan: true);
        $this->actingAs($user);
        $path = $component === ContainerMap::class ? 'containers/map' : 'wines/timeline';

        $response = $this->get('/'.$role.'/'.$path)->assertOk();

        $this->assertSame($this->expectedActions($role, $actions), $this->pageHeader($response->getContent())['actions']);
    }

    /**
     * Control: la página sigue protegida por el rol y los botones nuevos no la abren a otros.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pagesOfTheWineryArea(): array
    {
        return [
            'mapa de depósitos' => ['/winery/containers/map', 'viticulturist'],
            'cronología de vinos' => ['/winery/wines/timeline', 'viticulturist'],
        ];
    }

    #[DataProvider('pagesOfTheWineryArea')]
    public function test_other_roles_still_cannot_open_the_winery_pages(string $url, string $role): void
    {
        $this->actingAs($this->userWithRole($role));

        $this->get($url)->assertForbidden();
    }

    public function test_a_page_without_actions_has_no_actions_container(): void
    {
        $this->actingAs($this->userWithRole('supervisor'));

        $header = $this->pageHeader(Livewire::test(SupervisorRequests::class)->html());

        $this->assertSame('Solicitudes y actas', $header['title']);
        $this->assertSame('Gestiona solicitudes enviadas a bodegas adscritas.', $header['description']);
        $this->assertNull($header['actions']);
    }

    public function test_the_producer_meteorology_header_keeps_its_title_and_description(): void
    {
        $this->actingAs($this->userWithRole('producer'));

        $header = $this->pageHeader(Livewire::test(Meteorology::class)->html());

        $this->assertSame('Meteorología', $header['title']);
        $this->assertSame('Datos meteorológicos en tiempo real de tus parcelas: temperatura, humedad, suelo, radiación y pronóstico.', $header['description']);
    }

    /**
     * @param list<array{0: string, 1: string}> $actions etiqueta y ruta sin el prefijo del rol
     *
     * @return list<array{text: string, href: string}>
     */
    private function expectedActions(string $role, array $actions): array
    {
        return array_map(fn (array $action) => ['text' => $action[0], 'href' => route("{$role}.{$action[1]}")], $actions);
    }

    /**
     * @param class-string $component
     */
    private function createContentFor(string $component, User $owner): void
    {
        if ($component === ContainerMap::class) {
            Container::factory()->create(['user_id' => $owner->id, 'name' => 'Depósito del mapa']);

            return;
        }

        Wine::create(['user_id' => $owner->id, 'name' => 'Tinto de la cronología', 'vintage' => 2025, 'wine_type' => 'red', 'status' => 'in_progress']);
    }

    private function userWithRole(string $role, bool $withFullPlan = false): User
    {
        return match ($role) {
            'viticulturist' => $this->makeViticulturist(),
            'winery' => $withFullPlan
                ? User::factory()->create(['role' => 'winery', 'email_verified_at' => now(), 'is_beta_user' => true, 'beta_ends_at' => null, 'beta_access_granted' => true])
                : $this->makeWinery(),
            'producer' => $this->makeProducer(),
            'supervisor' => User::factory()->create(['role' => 'supervisor', 'email_verified_at' => now(), 'can_login' => true]),
        };
    }

    private function makePlanting(User $owner): PlotPlanting
    {
        $plot = Plot::create([
            'viticulturist_id' => $owner->id,
            'name' => 'Parcela Cabecera',
            'reference' => 'CB-001',
            'area' => 2.0,
            'active' => true,
        ]);

        return PlotPlanting::create([
            'plot_id' => $plot->id,
            'grape_variety_id' => GrapeVariety::firstOrCreate(['code' => 'TEMP'], ['name' => 'Tempranillo', 'color' => 'red'])->id,
            'area_planted' => 2.0,
            'planting_year' => now()->year - 5,
            'status' => 'active',
        ]);
    }
}
