<?php

namespace Tests\Feature\View;

use App\Livewire\Clients\Create as CreateClient;
use App\Livewire\Clients\Edit as EditClient;
use App\Livewire\Producer\Harvest\PromoteToReception;
use App\Livewire\Viticulturist\AgriInsurance\Create as CreateInsurance;
use App\Livewire\Viticulturist\Campaign\Create as CreateFieldCampaign;
use App\Livewire\Viticulturist\DigitalNotebook\EstimatedYields\Create as CreateEstimatedYield;
use App\Livewire\Viticulturist\Inventory\CreateStock;
use App\Livewire\Viticulturist\Settings\Invoicing;
use App\Livewire\Viticulturist\Supplies\Create as CreateSupply;
use App\Livewire\Winery\Cellar\Containers\Additives\Create as CreateAdditive;
use App\Livewire\Winery\CellarOperations\Create as CreateCellarOperation;
use App\Livewire\Winery\Harvest\Campaigns\Create as CreateHarvestCampaign;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\Client;
use App\Models\Container;
use App\Models\GrapeVariety;
use App\Models\Harvest;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;
use Tests\ReadsFormActions;

/**
 * El pie de cada formulario (x-agro.form-actions) lleva el botón Cancelar hacia el listado del rol
 * que consume la vista y el botón de envío con la etiqueta del formulario.
 *
 * Antes, `:back-url` (que el componente no declara) dejaba el formulario sin Cancelar,
 * `submit-:label` dejaba «Guardar» en lugar de «Crear Cliente», «Guardar Stock»…, y el cuerpo o los
 * slots que pasaban la promoción de cosecha y los ajustes de facturación no llegaban a pintarse.
 *
 * Las rutas de Cancelar se escriben aquí con el prefijo del rol (viticulturist., winery., producer.)
 * y no con roleRoute(), para no comprobar el código bajo prueba con él mismo.
 */
class FormActionsRenderingTest extends ProducerTestCase
{
    use ReadsFormActions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('es');
    }

    /**
     * Rol que consume la vista, componente, ruta de Cancelar con sus parámetros y etiqueta de envío.
     *
     * @return array<string, array{0: string, 1: class-string, 2: string, 3: array<string, string>, 4: string}>
     */
    public static function forms(): array
    {
        return [
            // Compartido por los tres roles: solo la etiqueta (submit-:label)
            'viticultor · nuevo cliente' => ['viticulturist', CreateClient::class, 'viticulturist.clients.index', [], 'Crear Cliente'],
            'bodega · nuevo cliente' => ['winery', CreateClient::class, 'winery.clients.index', [], 'Crear Cliente'],
            'productor · nuevo cliente' => ['producer', CreateClient::class, 'producer.clients.index', [], 'Crear Cliente'],

            // Viticultor (y Productor, que reutiliza sus vistas): :back-url y submit-:label
            'viticultor · stock fitosanitario' => ['viticulturist', CreateStock::class, 'viticulturist.warehouse.index', ['tab' => 'fitosanitarios'], 'Guardar Stock'],
            'productor · stock fitosanitario' => ['producer', CreateStock::class, 'producer.warehouse.index', ['tab' => 'fitosanitarios'], 'Guardar Stock'],
            // Viticultor: solo :back-url (la etiqueta ya estaba bien)
            'viticultor · estimación de cosecha' => ['viticulturist', CreateEstimatedYield::class, 'viticulturist.digital-notebook.estimated-yields.index', [], 'Guardar Estimación'],
            'productor · estimación de cosecha' => ['producer', CreateEstimatedYield::class, 'producer.digital-notebook.estimated-yields.index', [], 'Guardar Estimación'],
            // Viticultor: la clave de la etiqueta está en inglés y su traducción al español es «Añadir suministro»
            'viticultor · nuevo suministro' => ['viticulturist', CreateSupply::class, 'viticulturist.warehouse.index', ['tab' => 'insumos'], 'Añadir suministro'],
            'productor · nuevo suministro' => ['producer', CreateSupply::class, 'producer.warehouse.index', ['tab' => 'insumos'], 'Añadir suministro'],

            // Bodega (y Productor, que reutiliza sus vistas): :back-url y submit-:label
            'bodega · operación de bodega' => ['winery', CreateCellarOperation::class, 'winery.cellar-operations.index', [], 'Guardar operación'],
            'productor · operación de bodega' => ['producer', CreateCellarOperation::class, 'producer.cellar-operations.index', [], 'Guardar operación'],
            // Bodega: solo submit-:label; el Productor llama a estas rutas «winery-campaigns»
            'bodega · campaña de vendimia' => ['winery', CreateHarvestCampaign::class, 'winery.campaigns.index', [], 'Crear Campaña'],
            'productor · campaña de vendimia' => ['producer', CreateHarvestCampaign::class, 'producer.winery-campaigns.index', [], 'Crear Campaña'],

            // Control: ya estaban bien y no deben cambiar
            'viticultor · póliza (props correctas)' => ['viticulturist', CreateInsurance::class, 'viticulturist.agri-insurance.index', [], 'Guardar Póliza'],
            'viticultor · campaña de campo (props en camelCase)' => ['viticulturist', CreateFieldCampaign::class, 'viticulturist.campaign.index', [], 'Crear Campaña'],
        ];
    }

    /**
     * @param class-string          $component
     * @param array<string, string> $cancelParameters
     */
    #[DataProvider('forms')]
    public function test_the_footer_cancels_to_the_list_of_the_role_and_names_its_submit_button(
        string $role,
        string $component,
        string $cancelRoute,
        array $cancelParameters,
        string $label,
    ): void {
        $this->actingAs($this->userWithRole($role));

        $html = Livewire::test($component)->html();

        $this->assertFormActions($html, route($cancelRoute, $cancelParameters), $label);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function roles(): array
    {
        return [
            'viticultor' => ['viticulturist'],
            'bodega' => ['winery'],
            'productor' => ['producer'],
        ];
    }

    #[DataProvider('roles')]
    public function test_the_client_edit_form_is_shared_by_the_three_roles(string $role): void
    {
        $user = $this->userWithRole($role);
        $client = Client::factory()->create(['user_id' => $user->id]);
        $this->actingAs($user);

        $html = Livewire::test(EditClient::class, ['client' => $client])->html();

        $this->assertFormActions($html, route("{$role}.clients.index"), 'Guardar Cambios');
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

    #[DataProvider('wineryRoles')]
    public function test_cancel_keeps_the_container_it_came_from(string $role): void
    {
        $user = $this->userWithRole($role);
        $container = Container::factory()->create(['user_id' => $user->id]);
        $this->actingAs($user);

        $html = Livewire::test(CreateAdditive::class, ['container' => $container])->html();

        $this->assertFormActions($html, route("{$role}.containers.additives.index", $container), 'Registrar aditivo');
    }

    public function test_the_invoicing_settings_form_names_its_submit_button_and_has_no_cancel(): void
    {
        $this->actingAs($this->makeViticulturist());

        $html = Livewire::test(Invoicing::class)->html();

        $this->assertFormActions($html, null, 'Guardar configuración');
    }

    public function test_the_promote_to_reception_form_cancels_to_the_notebook_harvest_and_names_its_submit_button(): void
    {
        $producer = $this->makeProducer();
        $harvest = $this->makeNotebookHarvest($producer);
        $this->actingAs($producer);

        $html = Livewire::test(PromoteToReception::class, ['notebookHarvest' => $harvest])->html();

        $this->assertFormActions($html, route('producer.digital-notebook.harvest.show', $harvest->id), 'Registrar en bodega');
    }

    public function test_the_buttons_follow_the_language_of_the_user(): void
    {
        $this->app->setLocale('en');
        $this->actingAs($this->makeWinery());
        $english = json_decode((string) file_get_contents(lang_path('en.json')), true);

        $html = Livewire::test(CreateCellarOperation::class)->html();

        $this->assertSame('Save operation', $english['Guardar operación']);
        $this->assertSame('Cancel', $english['Cancelar']);
        $this->assertFormActions($html, route('winery.cellar-operations.index'), 'Save operation');
        $this->assertSame('Cancel', $this->formActions($html)['cancel']['text']);
    }

    private function userWithRole(string $role): User
    {
        return match ($role) {
            'viticulturist' => $this->makeViticulturist(),
            'winery' => $this->makeWinery(),
            'producer' => $this->makeProducer(),
        };
    }

    private function makeNotebookHarvest(User $producer): Harvest
    {
        $plot = Plot::create([
            'viticulturist_id' => $producer->id,
            'name' => 'Parcela Pie de formulario',
            'reference' => 'FA-001',
            'area' => 2.0,
            'active' => true,
        ]);

        $planting = PlotPlanting::create([
            'plot_id' => $plot->id,
            'grape_variety_id' => GrapeVariety::firstOrCreate(['code' => 'TEMP'], ['name' => 'Tempranillo', 'color' => 'red'])->id,
            'area_planted' => 2.0,
            'planting_year' => now()->year - 5,
            'status' => 'active',
        ]);

        $activity = AgriculturalActivity::create([
            'plot_id' => $plot->id,
            'viticulturist_id' => $producer->id,
            'campaign_id' => Campaign::getOrCreateActiveForYear($producer->id, now()->year)->id,
            'activity_type' => 'harvest',
            'activity_date' => now()->toDateString(),
        ]);

        return Harvest::withoutEvents(fn () => Harvest::create([
            'activity_id' => $activity->id,
            'plot_planting_id' => $planting->id,
            'harvest_start_date' => now()->toDateString(),
            'total_weight' => 800,
            'status' => 'active',
        ]));
    }
}
