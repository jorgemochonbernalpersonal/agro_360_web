<?php

namespace Tests\Feature\Viticulturist;

use App\Models\AgriInsurance;
use App\Models\Campaign;
use App\Models\HarvestDeclaration;
use App\Models\PlotCost;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * BUG-24: Livewire enlaza el modelo de la URL con el argumento de `mount()` por
 * nombre. Si el parámetro de la ruta se llama distinto, `mount()` recibe un
 * modelo vacío y la comprobación de propiedad responde 403 también al dueño.
 */
class EditRouteModelBindingTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = 'REGISTRO-BUG24';

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function editRoutes(): array
    {
        return [
            'viticultor, declaraciones de cosecha' => ['viticulturist', 'viticulturist.harvest-declarations.edit', 'makeHarvestDeclaration'],
            'productor, declaraciones de cosecha' => ['producer', 'producer.harvest-declarations.edit', 'makeHarvestDeclaration'],
            'viticultor, seguros agrarios' => ['viticulturist', 'viticulturist.agri-insurance.edit', 'makeAgriInsurance'],
            'productor, seguros agrarios' => ['producer', 'producer.agri-insurance.edit', 'makeAgriInsurance'],
            'viticultor, costes de parcela' => ['viticulturist', 'viticulturist.plot-costs.edit', 'makePlotCost'],
            'productor, costes de parcela' => ['producer', 'producer.plot-costs.edit', 'makePlotCost'],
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

    private function makeHarvestDeclaration(User $owner): Model
    {
        return HarvestDeclaration::create([
            'viticulturist_id' => $owner->id,
            'campaign_id' => Campaign::factory()->forViticulturist($owner)->create()->id,
            'declaration_year' => 2024,
            'declaration_date' => '2024-11-15',
            'authority' => self::MARKER,
            'status' => 'draft',
            'active' => true,
        ]);
    }

    private function makeAgriInsurance(User $owner): Model
    {
        return AgriInsurance::factory()->create([
            'viticulturist_id' => $owner->id,
            'insurance_company' => self::MARKER,
        ]);
    }

    private function makePlotCost(User $owner): Model
    {
        return PlotCost::factory()->create([
            'viticulturist_id' => $owner->id,
            'description' => self::MARKER,
        ]);
    }
}
