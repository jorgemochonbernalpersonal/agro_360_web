<?php

namespace Tests\Feature\Api\Winery;

use App\Models\BottlingAuthorization;
use App\Models\EcoCertification;
use App\Models\SanitaryRegistration;
use App\Models\User;
use App\Models\WineryDocument;
use Carbon\Carbon;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Los endpoints de Bodega que exponen «expiring_soon» reflejan la ventana de 30 días naturales
 * sin cambiar la estructura del JSON. Reloj fijo: 20/11/2026 a mediodía.
 */
class ExpiringSoonApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Días hasta la caducidad (negativo: ya caducó) => expiring_soon esperado.
     */
    private const WINDOW = [
        'caducó ayer' => [-1, false],
        'caduca hoy' => [0, false],
        'caduca en 10 días' => [10, true],
        'caduca en 29 días' => [29, true],
        'caduca en 30 días' => [30, true],
        'caduca en 31 días' => [31, false],
        'caduca en 365 días' => [365, false],
        'sin fecha' => [null, false],
    ];

    private User $winery;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 12:00:00');

        $this->winery = User::factory()->winery()->create(['can_login' => true]);
        Sanctum::actingAs($this->winery, ['*']);
    }

    /**
     * @return iterable<string, array{0: string, 1: Closure(User, ?string): mixed, 2: int|null, 3: bool}>
     */
    public static function window(): iterable
    {
        foreach (self::endpoints() as $endpoint => [$path, $create]) {
            foreach (self::WINDOW as $case => [$days, $expected]) {
                yield "{$endpoint}: {$case}" => [$path, $create, $days, $expected];
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: Closure(User, ?string): mixed, 2: list<string>}>
     */
    public static function structures(): iterable
    {
        foreach (self::endpoints() as $endpoint => $definition) {
            yield $endpoint => $definition;
        }
    }

    #[DataProvider('window')]
    public function test_show_reports_expiring_soon_for_the_30_day_window(string $path, Closure $create, ?int $days, bool $expected): void
    {
        $record = $create($this->winery, $days === null ? null : Carbon::today()->addDays($days)->toDateString());

        $response = $this->getJson("/api/v1/winery/{$path}/{$record->id}")->assertOk();

        $this->assertSame($expected, $response->json('data.expiring_soon'));
    }

    #[DataProvider('structures')]
    public function test_index_reports_the_same_flag_for_each_record(string $path, Closure $create): void
    {
        $soon = $create($this->winery, '2026-11-30');
        $far = $create($this->winery, '2026-12-21');
        $farAway = $create($this->winery, '2027-11-20');

        $flags = collect($this->getJson("/api/v1/winery/{$path}")->assertOk()->json('data'))
            ->pluck('expiring_soon', 'id')
            ->sortKeys()
            ->all();

        $this->assertSame([
            $soon->id => true,
            $far->id => false,
            $farAway->id => false,
        ], $flags);
    }

    /**
     * @param list<string> $keys
     */
    #[DataProvider('structures')]
    public function test_the_json_structure_is_unchanged(string $path, Closure $create, array $keys): void
    {
        $record = $create($this->winery, '2026-11-30');

        $data = $this->getJson("/api/v1/winery/{$path}/{$record->id}")->assertOk()->json('data');

        $this->assertSame($keys, array_keys($data));
        $this->assertIsBool($data['expiring_soon']);
    }

    /**
     * Ruta, forma de crear el registro y claves del JSON de cada endpoint.
     *
     * @return array<string, array{0: string, 1: Closure(User, ?string): mixed, 2: list<string>}>
     */
    private static function endpoints(): array
    {
        return [
            'documents' => ['documents', fn (User $user, ?string $date) => WineryDocument::create([
                'user_id' => $user->id,
                'title' => 'Licencia',
                'document_type' => 'license',
                'expiry_date' => $date,
            ]), [
                'id', 'title', 'document_type', 'type_label', 'reference_number', 'issue_date', 'expiry_date',
                'issuing_authority', 'active', 'expiring_soon', 'expired', 'notes', 'created_at',
            ]],
            'bottling-authorizations' => ['bottling-authorizations', fn (User $user, ?string $date) => BottlingAuthorization::create([
                'user_id' => $user->id,
                'authorization_number' => 'AUT-0001',
                'valid_until' => $date,
            ]), [
                'id', 'authorization_number', 'authorization_type', 'type_label', 'wine_id', 'wine_name',
                'authorized_volume_liters', 'valid_from', 'valid_until', 'issuing_authority', 'status',
                'status_label', 'expiring_soon', 'conditions', 'notes', 'created_at',
            ]],
            'eco-certifications' => ['eco-certifications', fn (User $user, ?string $date) => EcoCertification::create([
                'user_id' => $user->id,
                'name' => 'Certificación ecológica',
                'valid_until' => $date,
            ]), [
                'id', 'name', 'certification_type', 'type_label', 'certifying_body', 'certificate_number',
                'valid_from', 'valid_until', 'status', 'status_label', 'expiring_soon', 'notes', 'created_at',
            ]],
            'sanitary-registrations' => ['sanitary-registrations', fn (User $user, ?string $date) => SanitaryRegistration::create([
                'user_id' => $user->id,
                'registration_number' => 'RS-0001',
                'renewal_date' => $date,
            ]), [
                'id', 'registration_number', 'registration_type', 'type_label', 'activity_description',
                'registration_date', 'renewal_date', 'issuing_authority', 'status', 'status_label',
                'expiring_soon', 'notes', 'created_at',
            ]],
        ];
    }
}
