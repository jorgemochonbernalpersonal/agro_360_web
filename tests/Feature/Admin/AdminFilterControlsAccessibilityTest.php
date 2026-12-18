<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminFilterControlsAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    public static function pages(): array
    {
        return [
            'leads' => ['admin.leads.index', ['Estado de contacto', 'Herramienta', 'Perfil']],
            'organizations' => ['admin.organizations.index', ['Tipo de organización']],
            'plots' => ['admin.plots.index', ['Estado', 'Rol']],
            'security log' => ['admin.security-log.index', ['Nivel', 'Evento', 'Desde', 'Hasta']],
            'sigpac' => ['admin.sigpac.index', ['Rol']],
            'support' => ['admin.support.index', ['Estado', 'Tipo', 'Prioridad']],
            'notifications' => ['admin.notifications.index', ['Rol', 'Email verificado', 'Estado']],
            'settings' => ['admin.settings.index', ['Fecha límite beta por defecto', 'Longitud mínima de contraseña']],
        ];
    }

    #[DataProvider('pages')]
    public function test_filter_and_form_controls_have_an_accessible_name(string $route, array $labels): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);

        $response = $this->actingAs($admin)->get(route($route))->assertOk();

        foreach ($labels as $label) {
            $response->assertSee('aria-label="'.$label.'"', false);
        }
    }

    public function test_subscription_filters_have_an_accessible_name(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);

        $this->actingAs($admin)->get(route('admin.subscriptions.index'))->assertOk()
            ->assertSee('aria-label="Plan"', false)
            ->assertSee('aria-label="Estado"', false);
    }
}
