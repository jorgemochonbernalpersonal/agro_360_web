<?php

namespace Tests\Feature\Viticulturist;

use App\Livewire\Viticulturist\AgriInsurance\Index as AgriInsuranceIndex;
use App\Livewire\Viticulturist\FieldApplicators\Index as FieldApplicatorsIndex;
use App\Models\AgriInsurance;
use App\Models\FieldApplicator;
use App\Models\User;
use Carbon\Carbon;
use Closure;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ViticulturistTestCase;
use Tests\ReadsStatusBadges;

/**
 * Las listas de seguros agrarios y aplicadores ROPO (Viticultor y Productor comparten clases y
 * vistas) marcan como próximos solo los registros que caducan en 30 días o menos.
 * Reloj fijo: 20/11/2026 a mediodía.
 */
class ExpiringSoonBadgesTest extends ViticulturistTestCase
{
    use ReadsStatusBadges;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 12:00:00');
        $this->app->setLocale('es');
    }

    /**
     * Componente, creación del registro y marcador de «próximo» (texto suelto o badge).
     *
     * @return iterable<string, array{0: string, 1: class-string, 2: Closure(User, string): mixed, 3: string, 4: bool}>
     */
    public static function pages(): iterable
    {
        $pages = [
            'seguros agrarios' => [
                AgriInsuranceIndex::class,
                fn (User $user, string $date) => AgriInsurance::create([
                    'viticulturist_id' => $user->id,
                    'insurance_company' => "Aseguradora {$date}",
                    'coverage_type' => 'hail',
                    'start_date' => '2026-01-01',
                    'end_date' => $date,
                    'status' => 'active',
                ]),
                'Vence pronto',
                false,
            ],
            'aplicadores ROPO' => [
                FieldApplicatorsIndex::class,
                fn (User $user, string $date) => FieldApplicator::create([
                    'viticulturist_id' => $user->id,
                    'name' => "Aplicador {$date}",
                    'ropo_number' => "ROPO-{$date}",
                    'ropo_expiry_date' => $date,
                ]),
                'Próximo',
                true,
            ],
        ];

        foreach (['viticultor' => 'viticulturist', 'productor' => 'producer'] as $roleName => $role) {
            foreach ($pages as $page => [$component, $create, $marker, $isBadge]) {
                yield "{$page} ({$roleName})" => [$role, $component, $create, $marker, $isBadge];
            }
        }
    }

    /**
     * @param class-string $component
     */
    #[DataProvider('pages')]
    public function test_only_records_expiring_within_30_days_show_the_marker(string $role, string $component, Closure $create, string $marker, bool $isBadge): void
    {
        $user = $this->makeUserWithRole($role);
        $create($user, '2026-11-30');
        $create($user, '2026-12-21');
        $create($user, '2027-11-20');

        $this->actingAs($user);

        $page = Livewire::test($component)
            ->assertSee('30/11/2026')
            ->assertSee('21/12/2026')
            ->assertSee('20/11/2027');

        $this->assertSame(
            1,
            $this->countMarkers($page->html(), $marker, $isBadge),
            'solo el registro que caduca en 10 días debe llevar el marcador'
        );
    }

    private function countMarkers(string $html, string $marker, bool $isBadge): int
    {
        if (! $isBadge) {
            return substr_count($html, $marker);
        }

        return count(array_filter($this->statusBadges($html), fn (array $badge) => $badge['text'] === $marker));
    }

    private function makeUserWithRole(string $role): User
    {
        if ($role === 'viticulturist') {
            return $this->makeViticulturist();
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
