<?php

namespace Tests\Feature\Winery\Subproducts;

use App\Models\UnitOfMeasurement;
use App\Models\User;
use App\Models\WineSubproduct;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * Las pantallas de subproductos (Bodega y Productor comparten los componentes) muestran la unidad de
 * medida. La tabla units_of_measurement tiene la columna `symbol`; no existe `abbreviation`.
 */
class SubproductUnitsTest extends ProducerTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function roles(): array
    {
        return ['bodega' => ['winery'], 'productor' => ['producer']];
    }

    #[DataProvider('roles')]
    public function test_the_create_select_lists_every_unit_with_its_symbol(string $role): void
    {
        $owner = $this->ownerWithRole($role);
        [$litres, $kilograms] = [$this->unit('L', 'Litros', 'volume'), $this->unit('kg', 'Kilogramos', 'weight')];

        $html = $this->actingAs($owner)->get(route("{$role}.subproducts.create"))->assertOk()->getContent();

        $this->assertSame('Litros (L)', $this->optionLabel($html, $litres));
        $this->assertSame('Kilogramos (kg)', $this->optionLabel($html, $kilograms));
        $this->assertSame('Sin unidad', $this->optionLabel($html, null));
    }

    #[DataProvider('roles')]
    public function test_the_edit_select_lists_every_unit_with_its_symbol(string $role): void
    {
        $owner = $this->ownerWithRole($role);
        [$litres, $kilograms] = [$this->unit('L', 'Litros', 'volume'), $this->unit('kg', 'Kilogramos', 'weight')];
        $subproduct = $this->subproductOf($owner, 12.5, $kilograms);

        $html = $this->actingAs($owner)->get(route("{$role}.subproducts.edit", $subproduct))->assertOk()->getContent();

        $this->assertSame('Litros (L)', $this->optionLabel($html, $litres));
        $this->assertSame('Kilogramos (kg)', $this->optionLabel($html, $kilograms));
        $this->assertSame('Sin unidad', $this->optionLabel($html, null));
    }

    #[DataProvider('roles')]
    public function test_the_list_shows_the_symbol_of_the_unit_next_to_the_quantity(string $role): void
    {
        $owner = $this->ownerWithRole($role);
        $this->subproductOf($owner, 12.5, $this->unit('kg', 'Kilogramos', 'weight'));
        $this->subproductOf($owner, 300, $this->unit('L', 'Litros', 'volume'));

        $html = $this->actingAs($owner)->get(route("{$role}.subproducts.index"))->assertOk()->getContent();

        $this->assertSame('kg', $this->unitShownNextTo('12.500', $html));
        $this->assertSame('L', $this->unitShownNextTo('300.000', $html));
    }

    #[DataProvider('roles')]
    public function test_a_subproduct_without_unit_is_listed_without_one(string $role): void
    {
        $owner = $this->ownerWithRole($role);
        $this->subproductOf($owner, 7.25, null);

        $html = $this->actingAs($owner)->get(route("{$role}.subproducts.index"))->assertOk()->getContent();

        $this->assertNull($this->unitShownNextTo('7.250', $html));
    }

    #[DataProvider('roles')]
    public function test_the_owner_of_another_subproduct_cannot_open_the_edit_form(string $role): void
    {
        $subproduct = $this->subproductOf($this->ownerWithRole($role), 12.5, null);

        $this->actingAs($this->ownerWithRole($role))
            ->get(route("{$role}.subproducts.edit", $subproduct))
            ->assertForbidden();
    }

    #[DataProvider('roles')]
    public function test_a_guest_is_sent_to_the_login(string $role): void
    {
        $this->get(route("{$role}.subproducts.index"))->assertRedirect(route('login'));
    }

    #[DataProvider('roles')]
    public function test_a_viticulturist_cannot_open_the_list(string $role): void
    {
        $this->actingAs($this->makeViticulturist())->get(route("{$role}.subproducts.index"))->assertForbidden();
    }

    private function ownerWithRole(string $role): User
    {
        return $role === 'producer' ? $this->makeProducer() : $this->makeWinery();
    }

    private function unit(string $symbol, string $name, string $type): UnitOfMeasurement
    {
        return UnitOfMeasurement::firstOrCreate(['symbol' => $symbol], ['name' => $name, 'type' => $type]);
    }

    private function subproductOf(User $owner, float $quantity, ?UnitOfMeasurement $unit): WineSubproduct
    {
        return WineSubproduct::create([
            'user_id' => $owner->id,
            'type' => array_key_first(WineSubproduct::TYPES),
            'subproduct_date' => today(),
            'quantity' => $quantity,
            'unit_of_measurement_id' => $unit?->id,
            'destination' => array_key_first(WineSubproduct::DESTINATIONS),
            'created_by' => $owner->id,
        ]);
    }

    /**
     * Texto visible de la opción del selector de unidades (la opción vacía si no se indica unidad).
     */
    private function optionLabel(string $html, ?UnitOfMeasurement $unit): string
    {
        $value = preg_quote((string) $unit?->id, '/');

        $this->assertSame(
            1,
            preg_match('/<(?:option|ui-option)\b[^>]*\bvalue="'.$value.'"[^>]*>(.*?)<\/(?:option|ui-option)>/s', $this->unitSelect($html), $option),
            'No se ha encontrado la opción del selector de unidades.'
        );

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($option[1])));
    }

    /**
     * Solo el selector de la unidad: la opción vacía también existe en los demás selectores del formulario.
     */
    private function unitSelect(string $html): string
    {
        $this->assertSame(
            1,
            preg_match('/wire:model="unit_of_measurement_id".*?<\/(?:select|ui-select)>/s', $html, $select),
            'No se ha encontrado el selector de unidades.'
        );

        return $select[0];
    }

    /**
     * Unidad que la tarjeta del listado pinta justo después de la cantidad; null si no pinta ninguna.
     * Entre la cantidad y la etiqueta Livewire intercala comentarios HTML, que se saltan.
     */
    private function unitShownNextTo(string $quantity, string $html): ?string
    {
        $found = preg_match(
            '/'.preg_quote($quantity, '/').'\s*(?:<!--.*?-->\s*)*(?:<span[^>]*>\s*([^<]*?)\s*<\/span>|<\/p>)/s',
            $html,
            $match
        );

        $this->assertSame(1, $found, "No se ha encontrado la cantidad {$quantity} en el listado.");

        return ($match[1] ?? '') === '' ? null : $match[1];
    }
}
