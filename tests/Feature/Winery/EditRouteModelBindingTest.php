<?php

namespace Tests\Feature\Winery;

use App\Models\ExternalGrape;
use App\Models\LabelBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regresión de BUG-24: `mount()` pide `$grape` y `$batch`, así que las rutas de
 * edición de uva externa y de lotes de etiquetas deben declarar `{grape}` y `{batch}`.
 */
class EditRouteModelBindingTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = 'REGISTRO-RUTA-BODEGA';

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function editRoutes(): array
    {
        return [
            'bodega, uva externa' => ['winery', 'winery.external-grape.edit', 'makeExternalGrape'],
            'productor, uva externa' => ['producer', 'producer.external-grape.edit', 'makeExternalGrape'],
            'bodega, lotes de etiquetas' => ['winery', 'winery.label-batches.edit', 'makeLabelBatch'],
            'productor, lotes de etiquetas' => ['producer', 'producer.label-batches.edit', 'makeLabelBatch'],
        ];
    }

    #[DataProvider('editRoutes')]
    public function test_owner_opens_the_edit_page_from_the_real_route(string $role, string $routeName, string $factory): void
    {
        $owner = $this->makeUser($role);
        $record = $this->{$factory}($owner);

        $this->actingAs($owner)
            ->get(route($routeName, $record))
            ->assertOk()
            ->assertSee(self::MARKER);
    }

    #[DataProvider('editRoutes')]
    public function test_another_user_with_the_same_role_is_forbidden(string $role, string $routeName, string $factory): void
    {
        $record = $this->{$factory}($this->makeUser($role));

        $this->actingAs($this->makeUser($role))
            ->get(route($routeName, $record))
            ->assertForbidden();
    }

    #[DataProvider('editRoutes')]
    public function test_unknown_record_is_not_found(string $role, string $routeName): void
    {
        $this->actingAs($this->makeUser($role))
            ->get(route($routeName, 999999))
            ->assertNotFound();
    }

    private function makeUser(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'email_verified_at' => now(),
            'can_login' => true,
            'is_beta_user' => true,
            'beta_ends_at' => now()->addYear(),
            'beta_access_granted' => true,
        ]);
    }

    private function makeExternalGrape(User $owner): Model
    {
        return ExternalGrape::create([
            'user_id' => $owner->id,
            'supplier_name' => self::MARKER,
            'grape_type' => 'grapes',
            'total_weight_kg' => 500,
            'used_weight_kg' => 0,
            'entry_date' => today(),
            'status' => 'available',
        ]);
    }

    private function makeLabelBatch(User $owner): Model
    {
        return LabelBatch::create([
            'user_id' => $owner->id,
            'name' => self::MARKER,
            'source' => 'own',
            'start_number' => 1,
            'end_number' => 200,
            'total_quantity' => 200,
            'used_quantity' => 0,
            'wasted_quantity' => 0,
        ]);
    }
}
