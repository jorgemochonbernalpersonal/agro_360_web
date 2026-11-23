<?php

namespace Tests\Feature\Winery\Subproducts;

use App\Livewire\Winery\Subproducts\Create;
use App\Livewire\Winery\Subproducts\Edit;
use App\Models\User;
use App\Models\WineSubproduct;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * Bodega y Productor comparten los componentes de subproductos, pero cada rol tiene su propio prefijo de
 * rutas: tras guardar, cada uno debe volver a su listado (winery.* o producer.*).
 */
class SubproductSaveRedirectTest extends ProducerTestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function roles(): array
    {
        return ['bodega' => ['winery'], 'productor' => ['producer']];
    }

    #[DataProvider('roles')]
    public function test_creating_saves_the_subproduct_and_returns_to_the_list_of_the_role(string $role): void
    {
        $owner = $this->ownerWithRole($role);

        Livewire::actingAs($owner)->test(Create::class)
            ->set('type', array_key_first(WineSubproduct::TYPES))
            ->set('subproduct_date', '2026-10-05')
            ->set('quantity', '125.5')
            ->set('destination', array_key_first(WineSubproduct::DESTINATIONS))
            ->set('destination_name', 'Destilería Norte')
            ->set('lot_number', 'L-77')
            ->set('notes', 'Primera prensada')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', type: 'success', message: 'Subproducto registrado correctamente.')
            ->assertRedirect(route("{$role}.subproducts.index"));

        $this->assertSame('Subproducto registrado correctamente.', session('message'));
        $this->assertSame(1, WineSubproduct::count());
        $this->assertDatabaseHas('wine_subproducts', [
            'user_id' => $owner->id,
            'created_by' => $owner->id,
            'type' => array_key_first(WineSubproduct::TYPES),
            'quantity' => 125.5,
            'destination_name' => 'Destilería Norte',
            'lot_number' => 'L-77',
            'notes' => 'Primera prensada',
        ]);
    }

    #[DataProvider('roles')]
    public function test_editing_saves_the_changes_and_returns_to_the_list_of_the_role(string $role): void
    {
        $owner = $this->ownerWithRole($role);
        $subproduct = $this->subproductOf($owner);

        Livewire::actingAs($owner)->test(Edit::class, ['subproduct' => $subproduct])
            ->set('quantity', '200')
            ->set('notes', 'Revisado')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', type: 'success', message: 'Subproducto actualizado correctamente.')
            ->assertRedirect(route("{$role}.subproducts.index"));

        $this->assertSame('Subproducto actualizado correctamente.', session('message'));
        $this->assertDatabaseHas('wine_subproducts', [
            'id' => $subproduct->id,
            'user_id' => $owner->id,
            'quantity' => 200,
            'notes' => 'Revisado',
        ]);
    }

    public function test_a_producer_entering_through_the_winery_url_still_returns_to_the_producer_list(): void
    {
        $producer = $this->makeProducer();

        $this->actingAs($producer)->get(route('winery.subproducts.create'))->assertOk();

        Livewire::actingAs($producer)->test(Create::class)
            ->set('type', array_key_first(WineSubproduct::TYPES))
            ->set('quantity', '10')
            ->set('destination', array_key_first(WineSubproduct::DESTINATIONS))
            ->call('save')
            ->assertRedirect(route('producer.subproducts.index'));
    }

    #[DataProvider('roles')]
    public function test_another_owner_cannot_edit_the_subproduct_and_it_is_left_untouched(string $role): void
    {
        $subproduct = $this->subproductOf($this->ownerWithRole($role));

        Livewire::actingAs($this->ownerWithRole($role))
            ->test(Edit::class, ['subproduct' => $subproduct])
            ->assertForbidden();

        $this->assertDatabaseHas('wine_subproducts', ['id' => $subproduct->id, 'quantity' => 100, 'notes' => null]);
    }

    private function ownerWithRole(string $role): User
    {
        return $role === 'producer' ? $this->makeProducer() : $this->makeWinery();
    }

    private function subproductOf(User $owner): WineSubproduct
    {
        return WineSubproduct::create([
            'user_id' => $owner->id,
            'type' => array_key_first(WineSubproduct::TYPES),
            'subproduct_date' => today(),
            'quantity' => 100,
            'destination' => array_key_first(WineSubproduct::DESTINATIONS),
            'created_by' => $owner->id,
        ]);
    }
}
