<?php

namespace Tests\Feature\Winery;

use App\Livewire\Winery\BottlingAuthorizations\Index as BottlingAuthorizationsIndex;
use App\Livewire\Winery\Documents\Index as DocumentsIndex;
use App\Livewire\Winery\EcoCertifications\Index as EcoCertificationsIndex;
use App\Livewire\Winery\SanitaryRegistrations\Index as SanitaryRegistrationsIndex;
use App\Models\BottlingAuthorization;
use App\Models\EcoCertification;
use App\Models\SanitaryRegistration;
use App\Models\User;
use App\Models\WineryDocument;
use Carbon\Carbon;
use Closure;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\WineryTestCase;
use Tests\ReadsStatusBadges;

/**
 * Las listas de Bodega y Productor (mismas clases Livewire y vistas) marcan «Próximo» solo los
 * registros que caducan en 30 días o menos. Reloj fijo: 20/11/2026 a mediodía.
 */
class ExpiringSoonBadgesTest extends WineryTestCase
{
    use ReadsStatusBadges;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 12:00:00');
        $this->app->setLocale('es');
    }

    /**
     * @return iterable<string, array{0: string, 1: class-string, 2: Closure(User, string): mixed}>
     */
    public static function pages(): iterable
    {
        $pages = [
            'documentos' => [DocumentsIndex::class, fn (User $user, string $date) => WineryDocument::create([
                'user_id' => $user->id,
                'title' => "Documento {$date}",
                'document_type' => 'license',
                'expiry_date' => $date,
            ])],
            'autorizaciones de embotellado' => [BottlingAuthorizationsIndex::class, fn (User $user, string $date) => BottlingAuthorization::create([
                'user_id' => $user->id,
                'authorization_number' => "AUT-{$date}",
                'valid_until' => $date,
            ])],
            'certificaciones ecológicas' => [EcoCertificationsIndex::class, fn (User $user, string $date) => EcoCertification::create([
                'user_id' => $user->id,
                'name' => "Certificación {$date}",
                'valid_until' => $date,
            ])],
            'registros sanitarios' => [SanitaryRegistrationsIndex::class, fn (User $user, string $date) => SanitaryRegistration::create([
                'user_id' => $user->id,
                'registration_number' => "RS-{$date}",
                'renewal_date' => $date,
            ])],
        ];

        foreach (['bodega' => 'winery', 'productor' => 'producer'] as $roleName => $role) {
            foreach ($pages as $page => [$component, $create]) {
                yield "{$page} ({$roleName})" => [$role, $component, $create];
            }
        }
    }

    /**
     * @param class-string $component
     */
    #[DataProvider('pages')]
    public function test_only_records_expiring_within_30_days_show_the_marker(string $role, string $component, Closure $create): void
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

        $markers = array_filter($this->statusBadges($page->html()), fn (array $badge) => $badge['text'] === 'Próximo');

        $this->assertCount(1, $markers, 'solo el registro que caduca en 10 días debe llevar el marcador');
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
