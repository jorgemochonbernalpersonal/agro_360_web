<?php

namespace Tests\Feature\Viticulturist\Personal;

use App\Livewire\Viticulturist\Personal\Show;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\User;
use Carbon\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ViticulturistTestCase;
use Tests\ReadsStatusBadges;

/**
 * Ficha de cuadrilla (Viticultor y Productor comparten componente y vista). El badge del carnet
 * fitosanitario de cada miembro se pinta según el estado que calcula CrewMember: verde si está
 * vigente, amarillo si caduca en 30 días o menos y rojo si ya caducó.
 *
 * Reloj fijo: 20/11/2026 a mediodía. La fecha de caducidad del carnet es DATE (sin hora).
 */
class ShowLicenseBadgeTest extends ViticulturistTestCase
{
    use ReadsStatusBadges;

    private const ROLES = ['viticultor' => 'viticulturist', 'productor' => 'producer'];

    /**
     * Días hasta la caducidad del carnet (negativo: ya caducó) => [estado, color del badge].
     */
    private const LICENSES = [
        'caduca en 10 días' => [10, 'Próximo a caducar', 'yellow'],
        'caduca en 30 días' => [30, 'Próximo a caducar', 'yellow'],
        'caduca en 31 días' => [31, 'Vigente', 'green'],
        'caduca en 365 días' => [365, 'Vigente', 'green'],
        'caducó ayer' => [-1, 'Caducado', 'red'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 12:00:00');
        $this->app->setLocale('es');
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: string, 3: string}>
     */
    public static function licenses(): iterable
    {
        foreach (self::ROLES as $roleName => $role) {
            foreach (self::LICENSES as $case => [$days, $status, $color]) {
                yield "{$roleName}: {$case}" => [$role, $days, $status, $color];
            }
        }
    }

    #[DataProvider('licenses')]
    public function test_license_badge_color(string $role, int $days, string $status, string $color): void
    {
        $leader = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'is_beta_user' => true,
            'beta_ends_at' => null,
            'can_login' => true,
        ]);
        $member = User::factory()->create(['role' => 'viticulturist', 'name' => 'Miembro de prueba']);

        $crew = Crew::create(['name' => 'Cuadrilla de prueba', 'viticulturist_id' => $leader->id]);
        CrewMember::create([
            'crew_id' => $crew->id,
            'viticulturist_id' => $member->id,
            'assigned_by' => $leader->id,
            'phytosanitary_license_number' => 'ES-0001',
            'license_expiry_date' => Carbon::today()->addDays($days)->toDateString(),
        ]);

        $this->actingAs($leader);

        $html = Livewire::test(Show::class, ['crew' => $crew])->assertSee('Miembro de prueba')->html();

        $painted = array_map(fn (array $badge) => "«{$badge['text']}» {$badge['color']}", $this->statusBadges($html));

        $this->assertContains("«{$status}» {$color}", $painted, 'Badges pintados: '.implode(', ', $painted));
    }
}
