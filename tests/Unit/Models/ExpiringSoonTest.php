<?php

namespace Tests\Unit\Models;

use App\Models\AgriInsurance;
use App\Models\BottlingAuthorization;
use App\Models\CrewMember;
use App\Models\EcoCertification;
use App\Models\FieldApplicator;
use App\Models\PlantingCertification;
use App\Models\SanitaryRegistration;
use App\Models\WineryDocument;
use Carbon\Carbon;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * «Próximo a caducar»: la fecha de caducidad es futura y está a 30 días naturales o menos.
 *
 * Todas las fechas son DATE (sin hora) y la app trabaja en UTC. Reloj fijo: 20/11/2026 a
 * mediodía. Con Carbon 3, $a->diffInDays($b) devuelve $b - $a, con signo y como float:
 * fecha->diffInDays(now()) es negativo para cualquier fecha futura y «<= 30» siempre se cumple.
 */
class ExpiringSoonTest extends TestCase
{
    private const TODAY = '2026-11-20';

    /**
     * Días hasta la caducidad (negativo: ya caducó) => ¿está próxima a caducar?
     */
    private const WINDOW = [
        'caducó hace 30 días' => [-30, false],
        'caducó ayer' => [-1, false],
        'caduca hoy' => [0, false],
        'caduca en 10 días' => [10, true],
        'caduca en 29 días' => [29, true],
        'caduca en 30 días' => [30, true],
        'caduca en 31 días' => [31, false],
        'caduca en 365 días' => [365, false],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(self::TODAY.' 12:00:00');
    }

    /**
     * @return iterable<string, array{0: Closure(?string): bool, 1: int, 2: bool}>
     */
    public static function window(): iterable
    {
        foreach (self::definitions() as $model => [$isExpiringSoon]) {
            foreach (self::WINDOW as $case => [$days, $expected]) {
                yield "{$model}: {$case}" => [$isExpiringSoon, $days, $expected];
            }
        }
    }

    /**
     * @return iterable<string, array{0: Closure(?string): bool}>
     */
    public static function subjects(): iterable
    {
        foreach (self::definitions() as $model => [$isExpiringSoon]) {
            yield $model => [$isExpiringSoon];
        }
    }

    /**
     * @return iterable<string, array{0: Closure(?string): bool}>
     */
    public static function nullableSubjects(): iterable
    {
        foreach (self::definitions() as $model => [$isExpiringSoon, $nullable]) {
            if ($nullable) {
                yield $model => [$isExpiringSoon];
            }
        }
    }

    #[DataProvider('window')]
    public function test_expiring_soon_within_30_days(Closure $isExpiringSoon, int $days, bool $expected): void
    {
        $date = Carbon::today()->addDays($days)->toDateString();

        $this->assertSame($expected, $isExpiringSoon($date));
    }

    #[DataProvider('subjects')]
    public function test_the_30_day_limit_does_not_depend_on_the_time_of_day(Closure $isExpiringSoon): void
    {
        foreach (['00:00:00', '00:00:01', '12:00:00', '23:59:59'] as $time) {
            Carbon::setTestNow(self::TODAY.' '.$time);

            $this->assertTrue($isExpiringSoon('2026-12-20'), "a 30 días, a las {$time}");
            $this->assertFalse($isExpiringSoon('2026-12-21'), "a 31 días, a las {$time}");
        }
    }

    /**
     * Se excluyen las 00:00:00 exactas: en ese instante la fecha de hoy aún no «ha pasado»
     * (isPast() es estricto), así que no es ni futura ni pasada.
     */
    #[DataProvider('subjects')]
    public function test_expiring_today_is_not_expiring_soon_at_any_time_of_the_day(Closure $isExpiringSoon): void
    {
        foreach (['00:00:01', '12:00:00', '23:59:59'] as $time) {
            Carbon::setTestNow(self::TODAY.' '.$time);

            $this->assertFalse($isExpiringSoon(self::TODAY), "caduca hoy, a las {$time}");
        }
    }

    #[DataProvider('nullableSubjects')]
    public function test_without_expiry_date_nothing_expires_soon(Closure $isExpiringSoon): void
    {
        $this->assertFalse($isExpiringSoon(null));
    }

    /**
     * Con estado activo, dentro de 10 días sí estarían próximos a caducar.
     *
     * @return array<string, array{0: Closure(): bool}>
     */
    public static function inactiveRecords(): array
    {
        $soon = '2026-11-30';

        return [
            'AgriInsurance pendiente' => [fn () => (new AgriInsurance(['status' => 'pending', 'end_date' => $soon]))->isExpiringSoon()],
            'AgriInsurance vencido' => [fn () => (new AgriInsurance(['status' => 'expired', 'end_date' => $soon]))->isExpiringSoon()],
            'AgriInsurance cancelado' => [fn () => (new AgriInsurance(['status' => 'cancelled', 'end_date' => $soon]))->isExpiringSoon()],
            'PlantingCertification caducada' => [fn () => (new PlantingCertification(['status' => 'expired', 'expiry_date' => $soon]))->isExpiringSoon()],
            'PlantingCertification suspendida' => [fn () => (new PlantingCertification(['status' => 'suspended', 'expiry_date' => $soon]))->isExpiringSoon()],
            'PlantingCertification pendiente' => [fn () => (new PlantingCertification(['status' => 'pending', 'expiry_date' => $soon]))->isExpiringSoon()],
        ];
    }

    #[DataProvider('inactiveRecords')]
    public function test_only_active_records_expire_soon(Closure $isExpiringSoon): void
    {
        $this->assertFalse($isExpiringSoon());
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: bool}>
     */
    public static function ropoLimits(): array
    {
        return [
            'límite 7: a 7 días' => [7, 7, true],
            'límite 7: a 8 días' => [7, 8, false],
            'límite 7: a 30 días' => [7, 30, false],
            'límite 60: a 45 días' => [60, 45, true],
            'límite 60: a 60 días' => [60, 60, true],
            'límite 60: a 61 días' => [60, 61, false],
            'límite 60: a 365 días' => [60, 365, false],
        ];
    }

    #[DataProvider('ropoLimits')]
    public function test_ropo_honours_a_custom_limit(int $limit, int $days, bool $expected): void
    {
        $applicator = new FieldApplicator(['ropo_expiry_date' => Carbon::today()->addDays($days)->toDateString()]);

        $this->assertSame($expected, $applicator->isRopoExpiringSoon($limit));
    }

    /**
     * @return array<string, array{0: ?string, 1: ?int, 2: string}>
     */
    public static function licenseStatuses(): array
    {
        return [
            'sin carnet y sin fecha' => [null, null, 'No registrado'],
            'sin carnet aunque haya fecha futura' => [null, 10, 'No registrado'],
            'número de carnet vacío' => ['', 10, 'No registrado'],
            'con carnet y sin fecha' => ['ES-0001', null, 'Vigente'],
            'caducó ayer' => ['ES-0001', -1, 'Caducado'],
            'caduca hoy' => ['ES-0001', 0, 'Caducado'],
            'caduca en 10 días' => ['ES-0001', 10, 'Próximo a caducar'],
            'caduca en 30 días' => ['ES-0001', 30, 'Próximo a caducar'],
            'caduca en 31 días' => ['ES-0001', 31, 'Vigente'],
            'caduca en 365 días' => ['ES-0001', 365, 'Vigente'],
        ];
    }

    #[DataProvider('licenseStatuses')]
    public function test_crew_member_license_status(?string $number, ?int $days, string $expected): void
    {
        $member = new CrewMember([
            'phytosanitary_license_number' => $number,
            'license_expiry_date' => $days === null ? null : Carbon::today()->addDays($days)->toDateString(),
        ]);

        $this->assertSame($expected, $member->license_status);
    }

    /**
     * Cada modelo con la forma de preguntarle si está próximo a caducar y si admite fecha nula.
     *
     * @return array<string, array{0: Closure(?string): bool, 1: bool}>
     */
    private static function definitions(): array
    {
        return [
            'WineryDocument' => [fn (?string $date) => (new WineryDocument(['expiry_date' => $date]))->isExpiringSoon(), true],
            'BottlingAuthorization' => [fn (?string $date) => (new BottlingAuthorization(['valid_until' => $date]))->isExpiringSoon(), true],
            'EcoCertification' => [fn (?string $date) => (new EcoCertification(['valid_until' => $date]))->isExpiringSoon(), true],
            'SanitaryRegistration' => [fn (?string $date) => (new SanitaryRegistration(['renewal_date' => $date]))->isExpiringSoon(), true],
            'AgriInsurance' => [fn (?string $date) => (new AgriInsurance(['status' => 'active', 'end_date' => $date]))->isExpiringSoon(), false],
            'FieldApplicator' => [fn (?string $date) => (new FieldApplicator(['ropo_expiry_date' => $date]))->isRopoExpiringSoon(), true],
            'PlantingCertification' => [fn (?string $date) => (new PlantingCertification(['status' => 'active', 'expiry_date' => $date]))->isExpiringSoon(), true],
            'CrewMember' => [fn (?string $date) => (new CrewMember(['phytosanitary_license_number' => 'ES-0001', 'license_expiry_date' => $date]))->license_status === 'Próximo a caducar', true],
        ];
    }
}
