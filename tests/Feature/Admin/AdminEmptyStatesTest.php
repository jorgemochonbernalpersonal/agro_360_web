<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminEmptyStatesTest extends TestCase
{
    use RefreshDatabase;

    public static function emptyPages(): array
    {
        return [
            'support' => ['admin.support.index', 'No hay tickets que mostrar', 'No hay tickets con los filtros seleccionados'],
            'sigpac' => ['admin.sigpac.index', 'No se encontraron códigos SIGPAC', null],
            'subscriptions' => ['admin.subscriptions.index', 'No hay suscripciones', null],
            'leads' => ['admin.leads.index', 'Sin contactos', null],
        ];
    }

    #[DataProvider('emptyPages')]
    public function test_lists_without_results_show_their_own_empty_state(string $route, string $message, ?string $description): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);

        $response = $this->actingAs($admin)->get(route($route))->assertOk()->assertSee($message);

        if ($description !== null) {
            $response->assertSee($description);
        }
    }
}
