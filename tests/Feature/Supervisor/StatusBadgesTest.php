<?php

namespace Tests\Feature\Supervisor;

use App\Livewire\Supervisor\Dashboard;
use App\Livewire\Supervisor\Labels\Index as LabelsIndex;
use App\Livewire\Supervisor\Oversight\Growers\Show as GrowersShow;
use App\Livewire\Supervisor\Qualification\Index as QualificationIndex;
use App\Models\DoInspection;
use App\Models\DoLabel;
use App\Models\DoQualification;
use App\Models\SupervisorRequest;
use Livewire\Livewire;
use Tests\Feature\SupervisorTestCase;
use Tests\ReadsStatusBadges;

/**
 * Los estados textuales del Supervisor se muestran con la etiqueta legible y el color de su
 * dominio. x-agro.status-badge no los infiere: sin label ni color pintaba el código interno
 * («pending», «in_review»…) en un badge zinc.
 *
 * Los colores son los que el dominio ya usa en sus pantallas: las inspecciones, en
 * supervisor/inspection; las solicitudes, etiquetas y calificaciones, en sus constantes.
 */
class StatusBadgesTest extends SupervisorTestCase
{
    use ReadsStatusBadges;

    private const INSPECTION_BADGES = [
        'scheduled' => ['Programada', 'blue'],
        'in_progress' => ['En curso', 'yellow'],
        'completed' => ['Completada', 'green'],
        'cancelled' => ['Cancelada', 'red'],
    ];

    private const LABEL_BADGES = [
        'pending' => ['Pendiente', 'yellow'],
        'approved' => ['Aprobada', 'blue'],
        'issued' => ['Emitida', 'green'],
        'cancelled' => ['Cancelada', 'red'],
    ];

    private const QUALIFICATION_BADGES = [
        'qualified' => ['Calificado', 'green'],
        'disqualified' => ['Descalificado', 'red'],
        'pending' => ['Pendiente', 'yellow'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('es');
    }

    public function test_dashboard_upcoming_inspection_shows_its_label_and_color(): void
    {
        [$supervisor, $winery] = $this->makeSupervisorWithWinery();

        DoInspection::create([
            'supervisor_id' => $supervisor->id,
            'subject_type' => 'winery',
            'subject_id' => $winery->id,
            'inspection_date' => now()->addDays(3)->toDateString(),
            'status' => 'scheduled',
        ]);

        $html = Livewire::actingAs($supervisor)->test(Dashboard::class)->html();

        $this->assertStatusBadges($html, ['scheduled' => self::INSPECTION_BADGES['scheduled']]);
    }

    public function test_dashboard_active_requests_show_label_and_color_of_each_status(): void
    {
        [$supervisor, $winery] = $this->makeSupervisorWithWinery();

        foreach (['pending', 'in_review'] as $status) {
            SupervisorRequest::create([
                'supervisor_id' => $supervisor->id,
                'winery_id' => $winery->id,
                'type' => SupervisorRequest::TYPE_NONCONFORMITY,
                'status' => $status,
                'title' => 'Acta de prueba',
            ]);
        }

        $html = Livewire::actingAs($supervisor)->test(Dashboard::class)->html();

        $this->assertStatusBadges($html, [
            'pending' => ['Pendiente', 'yellow'],
            'in_review' => ['En revisión', 'blue'],
        ]);
    }

    public function test_labels_index_shows_label_and_color_of_every_status(): void
    {
        [$supervisor, $winery] = $this->makeSupervisorWithWinery();

        foreach (array_keys(self::LABEL_BADGES) as $status) {
            DoLabel::create([
                'supervisor_id' => $supervisor->id,
                'winery_id' => $winery->id,
                'vintage' => now()->year,
                'quantity_requested' => 100,
                'status' => $status,
            ]);
        }

        $html = Livewire::actingAs($supervisor)->test(LabelsIndex::class)->html();

        $this->assertStatusBadges($html, self::LABEL_BADGES);
    }

    public function test_grower_show_inspections_show_label_and_color_of_every_status(): void
    {
        $supervisor = $this->makeSupervisor();
        $viticulturist = $this->makeViticulturistForSupervisor($supervisor);

        foreach (array_keys(self::INSPECTION_BADGES) as $day => $status) {
            DoInspection::create([
                'supervisor_id' => $supervisor->id,
                'subject_type' => 'viticulturist',
                'subject_id' => $viticulturist->id,
                'inspection_date' => now()->subDays($day + 1)->toDateString(),
                'status' => $status,
            ]);
        }

        $html = Livewire::actingAs($supervisor)->test(GrowersShow::class, ['viticulturist' => $viticulturist])->html();

        $this->assertStatusBadges($html, self::INSPECTION_BADGES);
    }

    public function test_qualification_index_shows_label_and_color_of_every_result(): void
    {
        [$supervisor, $winery] = $this->makeSupervisorWithWinery();

        foreach (array_keys(self::QUALIFICATION_BADGES) as $result) {
            DoQualification::create([
                'supervisor_id' => $supervisor->id,
                'winery_id' => $winery->id,
                'vintage' => now()->year,
                'wine_name' => 'Vino de prueba',
                'result' => $result,
            ]);
        }

        $html = Livewire::actingAs($supervisor)->test(QualificationIndex::class)->html();

        $this->assertStatusBadges($html, self::QUALIFICATION_BADGES);
    }
}
