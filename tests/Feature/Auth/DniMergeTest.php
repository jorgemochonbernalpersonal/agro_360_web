<?php

namespace Tests\Feature\Auth;

use App\Livewire\Auth\Register;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DniMergeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dni_of_an_existing_record_never_grants_it(): void
    {
        $ghost = User::factory()->viticulturist()->create(['can_login' => false, 'dni' => '12345678A']);

        $this->register('nuevo@example.com', '12345678a')->assertHasErrors(['dni']);

        $this->assertGuest();
        $this->assertFalse($ghost->fresh()->can_login);
        $this->assertSame($ghost->email, $ghost->fresh()->email);
    }

    public function test_an_unused_dni_is_saved_on_a_new_account(): void
    {
        $this->register('maria@example.com', '11111111H')->assertHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'maria@example.com', 'dni' => '11111111H']);
    }

    public function test_registration_without_dni_still_works(): void
    {
        $this->register('sindni@example.com')->assertHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'sindni@example.com', 'dni' => null]);
    }

    public function test_an_active_dni_is_rejected(): void
    {
        User::factory()->create(['dni' => '12345678A', 'can_login' => true]);

        $this->register('clon@example.com', '12345678A')->assertHasErrors(['dni']);
    }

    public function test_an_invalid_dni_is_rejected(): void
    {
        $this->register('test@example.com', '12345 678 A!')->assertHasErrors(['dni']);
    }

    private function register(string $email, string $dni = '')
    {
        return Livewire::test(Register::class)
            ->set('role', 'viticulturist')
            ->set('name', 'Persona Sintetica')
            ->set('email', $email)
            ->set('dni', $dni)
            ->set('password', 'password123')
            ->set('password_confirmation', 'password123')
            ->call('register');
    }
}
