<?php

namespace Tests\Feature\Viticulturist;

use App\Livewire\Viticulturist\Calendar;
use App\Models\CommercialAuthorization;
use App\Models\FieldApplicator;
use App\Models\FieldEquipment;
use App\Models\User;
use Carbon\Carbon;
use Closure;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ViticulturistTestCase;

/**
 * Urgencia de los avisos de caducidad del calendario (ROPO, ITB y autorizaciones comerciales):
 * «danger» si ya venció o vence hoy, «warning» a 30 días o menos y «normal» más allá.
 *
 * Reloj fijo: 20/11/2026 a mediodía. Las tres fechas son DATE (sin hora).
 */
class CalendarExpiryUrgencyTest extends ViticulturistTestCase
{
    /**
     * Días hasta la caducidad (negativo: ya caducó) => urgencia esperada.
     */
    private const URGENCY = [
        'caducó hace 30 días' => [-30, 'danger'],
        'caducó ayer' => [-1, 'danger'],
        'caduca hoy' => [0, 'danger'],
        'caduca en 10 días' => [10, 'warning'],
        'caduca en 29 días' => [29, 'warning'],
        'caduca en 30 días' => [30, 'warning'],
        'caduca en 31 días' => [31, 'normal'],
        'caduca en 365 días' => [365, 'normal'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 12:00:00');
    }

    /**
     * @return iterable<string, array{0: string, 1: Closure(User, string): mixed, 2: int, 3: string}>
     */
    public static function urgencies(): iterable
    {
        foreach (self::sources() as $source => [$type, $create]) {
            foreach (self::URGENCY as $case => [$days, $urgency]) {
                yield "{$source}: {$case}" => [$type, $create, $days, $urgency];
            }
        }
    }

    #[DataProvider('urgencies')]
    public function test_alert_urgency(string $type, Closure $create, int $days, string $expected): void
    {
        $viticulturist = $this->makeViticulturist();
        $create($viticulturist, Carbon::today()->addDays($days)->toDateString());

        $this->actingAs($viticulturist);

        $events = Livewire::test(Calendar::class)
            ->instance()
            ->getEventsForPeriod(Carbon::today()->subDays(60), Carbon::today()->addDays(400))
            ->flatMap(fn ($day) => $day)
            ->where('type', $type);

        $this->assertCount(1, $events);
        $this->assertSame($expected, $events->first()['urgency']);
    }

    /**
     * Tipo de evento del calendario y forma de crear el registro que lo origina.
     *
     * @return array<string, array{0: string, 1: Closure(User, string): mixed}>
     */
    private static function sources(): array
    {
        return [
            'ROPO' => ['alert_ropo', fn (User $user, string $date) => FieldApplicator::create([
                'viticulturist_id' => $user->id,
                'name' => 'Aplicador',
                'ropo_number' => 'ROPO-0001',
                'ropo_expiry_date' => $date,
            ])],
            'ITB' => ['alert_itb', fn (User $user, string $date) => FieldEquipment::create([
                'viticulturist_id' => $user->id,
                'name' => 'Atomizador',
                'equipment_type' => 'sprayer',
                'next_inspection_date' => $date,
            ])],
            'autorización comercial' => ['alert_authorization', fn (User $user, string $date) => CommercialAuthorization::create([
                'viticulturist_id' => $user->id,
                'authorization_type' => 'planting_right',
                'issue_date' => '2024-01-01',
                'expiry_date' => $date,
            ])],
        ];
    }
}
