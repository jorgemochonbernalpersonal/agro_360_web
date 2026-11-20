<?php

namespace Tests\Feature\Winery\Alerts;

use App\Livewire\Winery\Alerts\Dashboard;
use App\Models\User;
use App\Models\WineryDocument;
use Carbon\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\WineryTestCase;

/**
 * Centro de alertas (Bodega y Productor comparten componente y vista). «Documentos próximos a
 * caducar» muestra «Caduca en N días» con días naturales enteros, sin decimales y sin cambiar a lo
 * largo del día. expiry_date es DATE (sin hora).
 *
 * Reloj fijo: 20/11/2026 a mediodía.
 */
class ExpiringDocumentDaysTest extends WineryTestCase
{
    private const ROLES = ['bodega' => 'winery', 'productor' => 'producer'];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 12:00:00');
        $this->app->setLocale('es');
    }

    /**
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function days(): iterable
    {
        foreach (self::ROLES as $roleName => $role) {
            foreach ([1, 10, 20, 30] as $days) {
                yield "{$roleName}: caduca en {$days} días" => [$role, $days];
            }
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function times(): iterable
    {
        foreach (['00:00:01', '08:30:00', '12:00:00', '23:59:59'] as $time) {
            yield "a las {$time}" => [$time];
        }
    }

    #[DataProvider('days')]
    public function test_the_days_left_are_whole_calendar_days(string $role, int $days): void
    {
        $this->assertDaysLeftShown($role, $days);
    }

    #[DataProvider('times')]
    public function test_the_days_left_do_not_change_during_the_day(string $time): void
    {
        Carbon::setTestNow('2026-11-20 '.$time);

        $this->assertDaysLeftShown('winery', 20);
    }

    private function assertDaysLeftShown(string $role, int $days): void
    {
        $user = User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'is_beta_user' => true,
            'beta_ends_at' => null,
            'beta_access_granted' => true,
        ]);

        $expiry = Carbon::today()->addDays($days);

        WineryDocument::create([
            'user_id' => $user->id,
            'title' => 'Licencia de prueba',
            'document_type' => 'license',
            'expiry_date' => $expiry->toDateString(),
        ]);

        $this->actingAs($user);

        $html = Livewire::test(Dashboard::class)->assertSee('Licencia de prueba')->html();

        preg_match('/Caduca en (\S+) días/u', $html, $shown);

        $this->assertSame((string) $days, $shown[1] ?? null, 'días que muestra el aviso');
        $this->assertMatchesRegularExpression(
            '/Caduca en '.$days.' días\s+\('.preg_quote($expiry->format('d/m/Y'), '/').'\)/u',
            $html
        );
    }
}
