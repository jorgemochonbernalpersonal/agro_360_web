<?php

namespace Tests\Unit\Services;

use App\Models\User;
use App\Models\Wine;
use App\Models\WineStockSnapshot;
use App\Services\DashboardAlertsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Alerta «Instantánea SILICIE desactualizada» de DashboardAlertsService, la que muestra la campana
 * de Bodega y Productor: avisa cuando la última instantánea de existencias tiene más de 30 días
 * naturales y el mensaje indica cuántos. snapshot_date es DATE (sin hora).
 *
 * Reloj fijo: 20/11/2026 a mediodía. Cuenta la instantánea más reciente del usuario, también la
 * de mosto.
 */
class DashboardAlertsServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-20';

    private const ROLES = ['bodega' => 'winery', 'productor' => 'producer'];

    /**
     * Días desde la última instantánea => días que debe indicar el aviso (null: sin aviso).
     */
    private const AGE = [
        'tomada hoy' => [0, null],
        'hace 10 días' => [10, null],
        'hace 30 días' => [30, null],
        'hace 31 días' => [31, 31],
        'hace 45 días' => [45, 45],
        'hace 365 días' => [365, 365],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('es');
        Carbon::setTestNow(self::TODAY.' 12:00:00');
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: int|null}>
     */
    public static function ages(): iterable
    {
        foreach (self::ROLES as $label => $role) {
            foreach (self::AGE as $case => [$days, $expectedDays]) {
                yield "{$label}: {$case}" => [$role, $days, $expectedDays];
            }
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function roles(): iterable
    {
        foreach (self::ROLES as $label => $role) {
            yield $label => [$role];
        }
    }

    #[DataProvider('ages')]
    public function test_stale_snapshot_alert_depends_on_the_age_of_the_last_snapshot(string $role, int $days, ?int $expectedDays): void
    {
        $alerts = $this->alerts($this->makeUserWithSnapshot($role, $days));

        $this->assertFalse($alerts->has('silicie_no_snapshot'));

        if ($expectedDays === null) {
            $this->assertFalse($alerts->has('silicie_stale_snapshot'));

            return;
        }

        $this->assertTrue($alerts->has('silicie_stale_snapshot'), "debería avisar con la última instantánea de hace {$days} días");
        $this->assertSame((string) $expectedDays, $this->daysIn($alerts->get('silicie_stale_snapshot')));
    }

    #[DataProvider('roles')]
    public function test_the_30_day_limit_does_not_depend_on_the_time_of_day(string $role): void
    {
        $thirty = $this->makeUserWithSnapshot($role, 30);
        $thirtyOne = $this->makeUserWithSnapshot($role, 31);

        foreach (['00:00:00', '00:00:01', '12:00:00', '23:59:59'] as $time) {
            Carbon::setTestNow(self::TODAY.' '.$time);

            $this->assertFalse($this->alerts($thirty)->has('silicie_stale_snapshot'), "a 30 días, a las {$time}");

            $alert = $this->alerts($thirtyOne)->get('silicie_stale_snapshot');

            $this->assertNotNull($alert, "a 31 días, a las {$time}");
            $this->assertSame('31', $this->daysIn($alert), "días indicados a las {$time}");
        }
    }

    #[DataProvider('roles')]
    public function test_stale_alert_keeps_its_content_and_destination(string $role): void
    {
        $alert = $this->alerts($this->makeUserWithSnapshot($role, 45))->get('silicie_stale_snapshot');

        $this->assertEquals([
            'id' => 'silicie_stale_snapshot',
            'type' => 'warning',
            'icon' => '📷',
            'title' => 'Instantánea SILICIE desactualizada',
            'message' => 'La última instantánea tiene 45 días — recomendable actualizar mensualmente',
            'action_url' => route("{$role}.silicie.dashboard"),
            'action_text' => 'Actualizar instantánea',
        ], $alert);
    }

    #[DataProvider('roles')]
    public function test_without_any_snapshot_only_the_informative_alert_is_shown(string $role): void
    {
        $alerts = $this->alerts($this->makeUser($role));

        $this->assertSame('info', $alerts->get('silicie_no_snapshot')['type']);
        $this->assertFalse($alerts->has('silicie_stale_snapshot'));
    }

    public function test_the_most_recent_snapshot_of_the_user_decides(): void
    {
        $user = $this->makeUserWithSnapshot('winery', 45);

        $this->assertTrue($this->alerts($user)->has('silicie_stale_snapshot'));

        $this->addSnapshot($user, 5);

        $this->assertFalse($this->alerts($user)->has('silicie_stale_snapshot'));
    }

    public function test_a_recent_must_snapshot_counts_as_the_latest(): void
    {
        $user = $this->makeUserWithSnapshot('winery', 45);

        $this->assertTrue($this->alerts($user)->has('silicie_stale_snapshot'));

        $this->addSnapshot($user, 5, isMust: true);

        $this->assertFalse($this->alerts($user)->has('silicie_stale_snapshot'));
    }

    public function test_snapshots_of_other_users_do_not_count(): void
    {
        $stale = $this->makeUserWithSnapshot('winery', 45);
        $this->makeUserWithSnapshot('winery', 0);

        $this->assertTrue($this->alerts($stale)->has('silicie_stale_snapshot'));
    }

    public function test_a_viticulturist_does_not_get_snapshot_alerts(): void
    {
        $winery = $this->makeUserWithSnapshot('winery', 45);
        $viticulturist = $this->makeUserWithSnapshot('viticulturist', 45);

        $this->assertTrue($this->alerts($winery)->has('silicie_stale_snapshot'));

        $this->assertFalse($this->alerts($viticulturist)->has('silicie_stale_snapshot'));
        $this->assertFalse($this->alerts($this->makeUser('viticulturist'))->has('silicie_no_snapshot'));
    }

    /**
     * @return Collection<string, array<string, mixed>>
     */
    private function alerts(User $user): Collection
    {
        Cache::flush();

        return (new DashboardAlertsService)->getAlerts($user)->keyBy('id');
    }

    /**
     * @param array<string, mixed> $alert
     */
    private function daysIn(array $alert): ?string
    {
        preg_match('/tiene (\S+) días/', $alert['message'], $matches);

        return $matches[1] ?? null;
    }

    private function makeUser(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    private function makeUserWithSnapshot(string $role, int $daysAgo): User
    {
        $user = $this->makeUser($role);

        $this->addSnapshot($user, $daysAgo);

        return $user;
    }

    private function addSnapshot(User $user, int $daysAgo, bool $isMust = false): void
    {
        $wine = Wine::firstOrCreate(['user_id' => $user->id], ['name' => 'Tinto', 'vintage' => 2025]);

        WineStockSnapshot::create([
            'user_id' => $user->id,
            'wine_id' => $wine->id,
            'snapshot_date' => Carbon::today()->subDays($daysAgo)->toDateString(),
            'quantity_liters' => 100,
            'is_must' => $isMust,
        ]);
    }
}
