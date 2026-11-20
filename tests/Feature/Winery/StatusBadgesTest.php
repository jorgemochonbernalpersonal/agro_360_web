<?php

namespace Tests\Feature\Winery;

use App\Livewire\Winery\Silicie\Dashboard as SilicieDashboard;
use App\Models\DoInspection;
use App\Models\DoLabel;
use App\Models\Harvest;
use App\Models\Invoice;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\WineryTestCase;
use Tests\ReadsStatusBadges;

/**
 * Las vistas compartidas de Bodega y Productor (denominación de origen y SILICIE) muestran
 * los estados textuales con su etiqueta legible y su color. x-agro.status-badge no los
 * infiere: sin label ni color pintaba el código interno («scheduled», «sent»…) en zinc.
 *
 * Los colores son los que el dominio ya usa en otras pantallas: inspecciones, en
 * supervisor/inspection; etiquetas, en DoLabel::STATUS_COLORS; salud de vendimia, en
 * análisis de calidad; facturas, en el PDF de factura.
 */
class StatusBadgesTest extends WineryTestCase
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

    private const HEALTH_BADGES = [
        'sano' => ['Sano', 'green'],
        'daño_leve' => ['Daño leve', 'amber'],
        'daño_moderado' => ['Daño moderado', 'orange'],
        'daño_grave' => ['Daño grave', 'red'],
    ];

    private const INVOICE_BADGES = [
        'sent' => ['Enviada', 'blue'],
        'paid' => ['Pagada', 'green'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('es');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function roles(): array
    {
        return [
            'bodega' => ['winery'],
            'productor' => ['producer'],
        ];
    }

    #[DataProvider('roles')]
    public function test_denomination_inspections_show_label_and_color_of_every_status(string $role): void
    {
        $user = $this->makeUserWithRole($role);
        $supervisor = $this->makeSupervisor();

        foreach (array_keys(self::INSPECTION_BADGES) as $status) {
            DoInspection::create([
                'supervisor_id' => $supervisor->id,
                'subject_type' => 'winery',
                'subject_id' => $user->id,
                'inspection_date' => now()->toDateString(),
                'status' => $status,
            ]);
        }

        $html = $this->actingAs($user)->get(route("{$role}.denomination.inspections.index"))->assertOk()->getContent();

        $this->assertStatusBadges($html, self::INSPECTION_BADGES);
    }

    #[DataProvider('roles')]
    public function test_denomination_labels_show_label_and_color_of_every_status(string $role): void
    {
        $user = $this->makeUserWithRole($role);
        $supervisor = $this->makeSupervisor();

        foreach (array_keys(self::LABEL_BADGES) as $status) {
            DoLabel::create([
                'supervisor_id' => $supervisor->id,
                'winery_id' => $user->id,
                'vintage' => now()->year,
                'quantity_requested' => 100,
                'status' => $status,
            ]);
        }

        $html = $this->actingAs($user)->get(route("{$role}.denomination.labels.index"))->assertOk()->getContent();

        $this->assertStatusBadges($html, self::LABEL_BADGES);
    }

    #[DataProvider('roles')]
    public function test_silicie_receptions_show_label_and_color_of_every_health_status(string $role): void
    {
        $user = $this->makeUserWithRole($role);

        foreach (array_keys(self::HEALTH_BADGES) as $status) {
            Harvest::factory()->create([
                'winery_id' => $user->id,
                'vintage' => now()->year,
                'health_status' => $status,
            ]);
        }

        $html = $this->actingAs($user)->get(route("{$role}.silicie.dashboard"))->assertOk()->getContent();

        $this->assertStatusBadges($html, self::HEALTH_BADGES);
    }

    #[DataProvider('roles')]
    public function test_silicie_sales_show_label_and_color_of_every_invoice_status(string $role): void
    {
        $user = $this->makeUserWithRole($role);

        foreach (array_keys(self::INVOICE_BADGES) as $status) {
            Invoice::factory()->create([
                'user_id' => $user->id,
                'status' => $status,
                'invoice_date' => now()->toDateString(),
            ]);
        }

        $html = Livewire::actingAs($user)->test(SilicieDashboard::class)->call('switchTab', 'outputs')->html();

        $this->assertStatusBadges($html, self::INVOICE_BADGES);
    }

    private function makeSupervisor(): User
    {
        return User::factory()->create(['role' => 'supervisor', 'email_verified_at' => now()]);
    }

    private function makeUserWithRole(string $role): User
    {
        if ($role === 'winery') {
            return $this->makeWinery();
        }

        return User::factory()->create([
            'role' => 'producer',
            'email_verified_at' => now(),
            'is_beta_user' => true,
            'beta_ends_at' => now()->addYear(),
            'beta_access_granted' => true,
        ]);
    }
}
