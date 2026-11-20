<?php

namespace Tests\Feature\Viticulturist\Viticulturists;

use App\Livewire\Viticulturist\Viticulturists\Edit;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S-9: el viticultor que creó una cuenta subordinada conservaba la edición de su
 * nombre y email después de que el titular la reclamara (can_login=true).
 * Cambiar el email y pedir «olvidé mi contraseña» permitía tomar la cuenta.
 */
class EditClaimedAccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_parent_cannot_open_the_identity_form_of_a_claimed_account(): void
    {
        $parent = $this->makeParent();
        $claimed = $this->makeSubViticulturist($parent, canLogin: true);

        $this->actingAs($parent);

        Livewire::test(Edit::class, ['viticulturist' => $claimed])
            ->assertForbidden();
    }

    public function test_identity_of_an_account_claimed_while_the_form_was_open_is_not_overwritten(): void
    {
        $parent = $this->makeParent();
        $sub = $this->makeSubViticulturist($parent, canLogin: false);
        $originalName = $sub->name;
        $originalEmail = $sub->email;

        $this->actingAs($parent);

        $component = Livewire::test(Edit::class, ['viticulturist' => $sub]);

        $sub->update(['can_login' => true]);

        $component->set('name', 'Nombre impuesto')
            ->set('email', 'correo-del-creador@example.com')
            ->call('save')
            ->assertForbidden();

        $fresh = $sub->fresh();
        $this->assertSame($originalEmail, $fresh->email);
        $this->assertSame($originalName, $fresh->name);
    }

    private function makeParent(): User
    {
        return User::factory()->create([
            'role' => 'viticulturist',
            'email_verified_at' => now(),
            'can_login' => true,
        ]);
    }

    private function makeSubViticulturist(User $parent, bool $canLogin): User
    {
        $sub = User::factory()->create([
            'role' => 'viticulturist',
            'can_login' => $canLogin,
        ]);

        WineryViticulturist::create([
            'viticulturist_id' => $sub->id,
            'source' => WineryViticulturist::SOURCE_VITICULTURIST,
            'parent_viticulturist_id' => $parent->id,
            'assigned_by' => $parent->id,
        ]);

        return $sub;
    }
}
