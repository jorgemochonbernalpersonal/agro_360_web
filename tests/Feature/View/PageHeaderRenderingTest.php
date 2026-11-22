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
use App\Livewire\Winery\Cellar\Containers\Show as ContainerDetail;
use App\Models\Campaign;
use App\Models\Container;
use App\Models\GrapeVariety;
use App\Models\PacDeclaration;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\User;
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

    private function userWithRole(string $role): User
    {
        return match ($role) {
            'viticulturist' => $this->makeViticulturist(),
            'winery' => $this->makeWinery(),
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
