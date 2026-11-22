<?php

namespace Tests\Feature\Winery\Wines;

use App\Models\Container;
use App\Models\UnitOfMeasurement;
use App\Models\User;
use App\Models\Wine;
use App\Models\WineAdditive;
use App\Models\WineLoss;
use App\Models\WinerySupply;
use App\Models\WineTransfer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * El detalle de un vino (Bodega y Productor comparten el mismo componente) muestra la unidad de cada
 * registro. La tabla units_of_measurement tiene la columna `symbol`; no existe `abbreviation`.
 */
class WineDetailUnitsTest extends ProducerTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function roles(): array
    {
        return ['bodega' => ['winery'], 'productor' => ['producer']];
    }

    #[DataProvider('roles')]
    public function test_the_detail_of_a_wine_without_records_opens(string $role): void
    {
        $wine = $this->wineOf($owner = $this->ownerWithRole($role));

        $this->assertStringEndsWith("/{$role}/wines/{$wine->id}", route("{$role}.wines.show", $wine));
        $this->actingAs($owner)->get(route("{$role}.wines.show", $wine))
            ->assertOk()
            ->assertSee('Tempranillo de la cuba');
    }

    #[DataProvider('roles')]
    public function test_the_detail_shows_the_symbol_of_the_unit_of_every_record(string $role): void
    {
        $wine = $this->wineWithRecords($owner = $this->ownerWithRole($role));

        $response = $this->actingAs($owner)->get(route("{$role}.wines.show", $wine))->assertOk();

        $response->assertSee('320.0 L');
        $response->assertSee('7.5 L');
        $response->assertSee('2.500 kg');
        $response->assertSee('Stock: 12.00 kg');
    }

    #[DataProvider('roles')]
    public function test_a_record_without_unit_is_listed_without_one(string $role): void
    {
        $wine = $this->wineWithRecords($owner = $this->ownerWithRole($role));

        $html = $this->actingAs($owner)->get(route("{$role}.wines.show", $wine))->assertOk()->getContent();

        $this->assertStringContainsString('Sulfuroso sin unidad', $html);
        $this->assertMatchesRegularExpression('/1\.250\s*</', $html);
    }

    #[DataProvider('roles')]
    public function test_the_diagram_labels_a_loss_with_its_unit(string $role): void
    {
        $wine = $this->wineWithRecords($owner = $this->ownerWithRole($role));

        $html = $this->actingAs($owner)->get(route("{$role}.wines.show", $wine))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<div class="mermaid[^"]*">(.*?)<\/div>/s', $html, $diagram));
        $this->assertStringContainsString("Merma\n7.5 L", html_entity_decode($diagram[1]));
    }

    public function test_the_unit_selects_offer_the_units_filtered_by_name_or_by_symbol(): void
    {
        $owner = $this->ownerWithRole('winery');
        $wine = $this->wineOf($owner);
        $this->unit('L', 'Litros', 'volume');
        $this->unit('kg', 'Kilogramos', 'weight');
        $this->unit('hL', 'Hectolitros', 'volume');
        UnitOfMeasurement::create(['name' => 'Litro alternativo', 'symbol' => 'L', 'type' => 'volume']);
        UnitOfMeasurement::create(['name' => 'Cajas', 'symbol' => 'cj', 'type' => 'count']);

        $response = $this->actingAs($owner)->get(route('winery.wines.show', $wine))->assertOk();

        $response->assertSee('L — Litros');
        $response->assertSee('kg — Kilogramos');
        $response->assertSee('hL — Hectolitros');
        $response->assertSee('L — Litro alternativo');
        $response->assertDontSee('Cajas');
    }

    #[DataProvider('roles')]
    public function test_the_owner_of_another_wine_cannot_open_the_detail(string $role): void
    {
        $wine = $this->wineWithRecords($this->ownerWithRole($role));

        $this->actingAs($this->ownerWithRole($role))->get(route("{$role}.wines.show", $wine))->assertForbidden();
    }

    #[DataProvider('roles')]
    public function test_a_guest_is_sent_to_the_login(string $role): void
    {
        $wine = $this->wineOf($this->ownerWithRole($role));

        $this->get(route("{$role}.wines.show", $wine))->assertRedirect(route('login'));
    }

    #[DataProvider('roles')]
    public function test_a_viticulturist_cannot_open_the_detail(string $role): void
    {
        $wine = $this->wineOf($this->ownerWithRole($role));

        $this->actingAs($this->makeViticulturist())->get(route("{$role}.wines.show", $wine))->assertForbidden();
    }

    private function ownerWithRole(string $role): User
    {
        return $role === 'producer'
            ? $this->makeProducer()
            : User::factory()->create(['role' => 'winery', 'email_verified_at' => now(), 'is_beta_user' => true, 'beta_ends_at' => null, 'beta_access_granted' => true]);
    }

    private function wineOf(User $owner): Wine
    {
        return Wine::create([
            'user_id' => $owner->id,
            'name' => 'Tempranillo de la cuba',
            'vintage' => 2024,
            'wine_type' => 'red',
            'volume_liters' => 1000,
            'status' => 'in_progress',
        ]);
    }

    private function unit(string $symbol, string $name, string $type): UnitOfMeasurement
    {
        return UnitOfMeasurement::firstOrCreate(['symbol' => $symbol], ['name' => $name, 'type' => $type]);
    }

    /**
     * Un registro de cada clase que muestra su unidad, otro sin unidad y un insumo con stock.
     * Una sola fila por relación: con varias, el aviso de carga perezosa de los tests saltaría por
     * un problema ajeno a este.
     */
    private function wineWithRecords(User $owner): Wine
    {
        $wine = $this->wineOf($owner);
        $litres = $this->unit('L', 'Litros', 'volume');
        $kilograms = $this->unit('kg', 'Kilogramos', 'weight');
        $from = Container::factory()->create(['user_id' => $owner->id, 'name' => 'Cuba de origen']);
        $to = Container::factory()->create(['user_id' => $owner->id, 'name' => 'Cuba de destino']);

        WineTransfer::create([
            'wine_id' => $wine->id,
            'from_container_id' => $from->id,
            'to_container_id' => $to->id,
            'quantity' => 320,
            'unit_of_measurement_id' => $litres->id,
            'transfer_type' => 'racking',
            'transfer_date' => today(),
        ]);
        WineLoss::create([
            'wine_id' => $wine->id,
            'loss_type' => 'evaporation',
            'quantity' => 7.5,
            'unit_of_measurement_id' => $litres->id,
            'loss_date' => today(),
        ]);
        WineAdditive::create([
            'wine_id' => $wine->id,
            'unit_of_measurement_id' => $kilograms->id,
            'additive_name' => 'Bentonita',
            'quantity' => 2.5,
            'application_date' => today(),
        ]);
        WineAdditive::create([
            'wine_id' => $wine->id,
            'additive_name' => 'Sulfuroso sin unidad',
            'quantity' => 1.25,
            'application_date' => today(),
        ]);
        WinerySupply::create([
            'user_id' => $owner->id,
            'name' => 'Bentonita sódica',
            'supply_type' => 'fining',
            'unit_of_measurement_id' => $kilograms->id,
            'current_stock' => 12,
            'active' => true,
        ]);

        return $wine;
    }
}
