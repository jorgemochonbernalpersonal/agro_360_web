<?php

namespace Tests\Feature\Viticulturist\Machinery;

use App\Livewire\Viticulturist\Machinery\Edit;
use App\Models\Machinery;
use App\Models\MachineryType;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

/**
 * Fase 0 — S-3: `Edit::$current_image` es una propiedad pública escribible
 * desde el cliente y `save()` la usaba como ruta de
 * `Storage::disk('public')->delete()` (borrado de ficheros ajenos) y como valor
 * persistido en `machinery.image`.
 */
class EditImageSecurityTest extends ViticulturistTestCase
{
    private MachineryType $type;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->type = MachineryType::firstOrCreate(['name' => 'Tractor'], ['active' => true]);
    }

    public function test_owner_replacing_the_image_deletes_the_previous_one_and_stores_the_new_one(): void
    {
        $owner = $this->makeViticulturist();
        Storage::disk('public')->put('machinery/original.jpg', 'original');
        $machinery = $this->makeMachinery($owner, 'machinery/original.jpg');

        $this->actingAs($owner);

        Livewire::test(Edit::class, ['machinery' => $machinery])
            ->set('image', UploadedFile::fake()->image('nueva.jpg'))
            ->call('save')
            ->assertHasNoErrors();

        Storage::disk('public')->assertMissing('machinery/original.jpg');

        $machinery->refresh();
        $this->assertNotSame('machinery/original.jpg', $machinery->image);
        Storage::disk('public')->assertExists($machinery->image);
    }

    public function test_owner_saving_without_new_image_keeps_the_current_one(): void
    {
        $owner = $this->makeViticulturist();
        Storage::disk('public')->put('machinery/original.jpg', 'original');
        $machinery = $this->makeMachinery($owner, 'machinery/original.jpg');

        $this->actingAs($owner);

        Livewire::test(Edit::class, ['machinery' => $machinery])
            ->set('name', 'Tractor renombrado')
            ->call('save')
            ->assertHasNoErrors();

        $machinery->refresh();
        $this->assertSame('Tractor renombrado', $machinery->name);
        $this->assertSame('machinery/original.jpg', $machinery->image);
        Storage::disk('public')->assertExists('machinery/original.jpg');
    }

    public function test_tampered_current_image_cannot_delete_a_file_that_is_not_the_machinerys_own(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();

        Storage::disk('public')->put('machinery/original.jpg', 'del atacante');
        Storage::disk('public')->put('machinery/de-la-victima.jpg', 'de la víctima');
        $this->makeMachinery($victim, 'machinery/de-la-victima.jpg');
        $machinery = $this->makeMachinery($attacker, 'machinery/original.jpg');

        $this->actingAs($attacker);

        $component = Livewire::test(Edit::class, ['machinery' => $machinery]);

        try {
            $component->set('current_image', 'machinery/de-la-victima.jpg');
        } catch (CannotUpdateLockedPropertyException) {
            // Con la propiedad bloqueada el cliente ni siquiera puede escribirla.
        }

        $component->set('image', UploadedFile::fake()->image('nueva.jpg'))
            ->call('save');

        Storage::disk('public')->assertExists('machinery/de-la-victima.jpg');
    }

    public function test_tampered_current_image_is_never_persisted_in_the_machinery_row(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();

        Storage::disk('public')->put('machinery/original.jpg', 'del atacante');
        Storage::disk('public')->put('machinery/de-la-victima.jpg', 'de la víctima');
        $this->makeMachinery($victim, 'machinery/de-la-victima.jpg');
        $machinery = $this->makeMachinery($attacker, 'machinery/original.jpg');

        $this->actingAs($attacker);

        $component = Livewire::test(Edit::class, ['machinery' => $machinery]);

        try {
            $component->set('current_image', 'machinery/de-la-victima.jpg');
        } catch (CannotUpdateLockedPropertyException) {
            //
        }

        $component->call('save');

        $this->assertSame('machinery/original.jpg', $machinery->fresh()->image);
    }

    public function test_current_image_property_cannot_be_written_from_the_client(): void
    {
        $owner = $this->makeViticulturist();
        $machinery = $this->makeMachinery($owner, 'machinery/original.jpg');

        $this->actingAs($owner);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(Edit::class, ['machinery' => $machinery])
            ->set('current_image', 'machinery/otro.jpg');
    }

    public function test_user_cannot_mount_edit_for_another_users_machinery(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();
        $machinery = $this->makeMachinery($victim, null);

        $this->actingAs($attacker)
            ->get(route('viticulturist.machinery.edit', $machinery))
            ->assertStatus(403);
    }

    private function makeMachinery(User $owner, ?string $image): Machinery
    {
        return Machinery::create([
            'name' => 'Tractor de '.$owner->id,
            'type' => 'Tractor',
            'machinery_type_id' => $this->type->id,
            'viticulturist_id' => $owner->id,
            'image' => $image,
            'active' => true,
            'is_rented' => false,
        ]);
    }
}
