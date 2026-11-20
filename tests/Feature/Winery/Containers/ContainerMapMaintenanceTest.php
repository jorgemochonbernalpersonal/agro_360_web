<?php

namespace Tests\Feature\Winery\Containers;

use App\Livewire\Winery\Cellar\Containers\Map;
use App\Models\Container;
use App\Models\User;
use Carbon\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\WineryTestCase;

/**
 * Mapa de bodega (Bodega y Productor comparten componente y vista). El próximo mantenimiento de un
 * depósito se marca en rojo si ya pasó («Mantenimiento pendiente»), en ámbar si ocurre dentro de
 * los próximos 7 días («Mant. el dd/mm») y sin marca más allá.
 *
 * next_maintenance_date es DATETIME: un input date guarda las 00:00 y la ventana de 7 días se mide
 * en tiempo transcurrido desde ahora, así que un mantenimiento con hora entra o sale por minutos.
 *
 * Reloj fijo: 20/11/2026 a mediodía.
 */
class ContainerMapMaintenanceTest extends WineryTestCase
{
    private const ROLES = ['bodega' => 'winery', 'productor' => 'producer'];

    /**
     * Próximo mantenimiento => marca esperada: «pending» (rojo), «soon» (ámbar) o «none».
     */
    private const MAINTENANCE = [
        'vencido hace 1 día' => ['2026-11-19 00:00:00', 'pending'],
        'vence hoy a las 00:00' => ['2026-11-20 00:00:00', 'pending'],
        'hoy a las 08:00, ya pasada' => ['2026-11-20 08:00:00', 'pending'],
        'hoy a las 18:00, aún por llegar' => ['2026-11-20 18:00:00', 'soon'],
        'en 3 días' => ['2026-11-23 00:00:00', 'soon'],
        'en 7 días a las 00:00' => ['2026-11-27 00:00:00', 'soon'],
        'en 7 días a las 11:59' => ['2026-11-27 11:59:00', 'soon'],
        'en 7 días a las 12:00 en punto' => ['2026-11-27 12:00:00', 'soon'],
        'en 7 días a las 12:01' => ['2026-11-27 12:01:00', 'none'],
        'en 8 días' => ['2026-11-28 00:00:00', 'none'],
        'en 30 días' => ['2026-12-20 00:00:00', 'none'],
        'en 365 días' => ['2027-11-20 00:00:00', 'none'],
        'sin fecha' => [null, 'none'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 12:00:00');
    }

    /**
     * @return iterable<string, array{0: string, 1: string|null, 2: string}>
     */
    public static function maintenance(): iterable
    {
        foreach (self::ROLES as $roleName => $role) {
            foreach (self::MAINTENANCE as $case => [$date, $expected]) {
                yield "{$roleName}: {$case}" => [$role, $date, $expected];
            }
        }
    }

    /**
     * Fechas sin hora: el resultado no cambia a lo largo del día.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function datesAtAnyTime(): iterable
    {
        $dates = ['2026-11-20' => 'pending', '2026-11-27' => 'soon', '2026-11-28' => 'none'];

        foreach (['00:00:01', '12:00:00', '23:59:59'] as $time) {
            foreach ($dates as $date => $expected) {
                yield "{$date} a las {$time}" => [$time, $date, $expected];
            }
        }
    }

    #[DataProvider('maintenance')]
    public function test_maintenance_marker(string $role, ?string $maintenance, string $expected): void
    {
        $this->assertMarker($this->mapHtml($role, $maintenance), $expected, $maintenance);
    }

    #[DataProvider('datesAtAnyTime')]
    public function test_the_marker_of_a_date_does_not_change_during_the_day(string $time, string $date, string $expected): void
    {
        Carbon::setTestNow("2026-11-20 {$time}");

        $this->assertMarker($this->mapHtml('winery', $date), $expected, $date);
    }

    private function mapHtml(string $role, ?string $maintenance): string
    {
        $user = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'is_beta_user' => true,
            'beta_ends_at' => null,
            'beta_access_granted' => true,
        ]);

        $container = Container::factory()->create([
            'user_id' => $user->id,
            'name' => 'Depósito de prueba',
            'capacity' => 1000,
            'used_capacity' => 0,
            'next_maintenance_date' => $maintenance,
        ]);

        $this->actingAs($user);

        return Livewire::test(Map::class)->assertSee($container->name)->html();
    }

    private function assertMarker(string $html, string $expected, ?string $maintenance): void
    {
        $this->assertSame($expected === 'pending' ? 1 : 0, substr_count($html, 'Mantenimiento pendiente'), 'marca roja');
        $this->assertSame($expected === 'soon' ? 1 : 0, substr_count($html, 'Mant. el '), 'marca ámbar');

        if ($expected === 'soon') {
            $this->assertStringContainsString('Mant. el '.Carbon::parse($maintenance)->format('d/m'), $html);
        }
    }
}
