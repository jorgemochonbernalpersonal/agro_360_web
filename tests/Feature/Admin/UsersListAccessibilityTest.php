<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Users\Index;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UsersListAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_icon_only_row_actions_have_an_accessible_name(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true, 'is_beta_user' => false]);
        User::factory()->create(['role' => 'winery', 'email_verified_at' => now(), 'can_login' => false, 'is_beta_user' => false]);

        Livewire::actingAs($admin)->test(Index::class)
            ->assertSeeHtml('aria-label="Ver detalle"')
            ->assertSeeHtml('aria-label="Desactivar usuario"')
            ->assertSeeHtml('aria-label="Activar usuario"');
    }

    public function test_selection_checkboxes_and_the_beta_date_have_an_accessible_name(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        User::factory()->create(['role' => 'winery', 'name' => 'Marta Prueba', 'email_verified_at' => now(), 'can_login' => true]);

        Livewire::actingAs($admin)->test(Index::class)
            ->assertSeeHtml('aria-label="Fecha de fin de beta"')
            ->assertSeeHtml('aria-label="Seleccionar todos los usuarios de la página"')
            ->assertSeeHtml('aria-label="Seleccionar a Marta Prueba"');
    }

    public function test_secondary_row_actions_live_in_a_labelled_menu_without_losing_any_action(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        $target = User::factory()->create(['role' => 'viticulturist', 'name' => 'Marta Prueba', 'email_verified_at' => now(), 'can_login' => true, 'is_beta_user' => false, 'is_founder' => false]);

        $component = Livewire::actingAs($admin)->test(Index::class)
            ->assertSeeHtml('aria-label="Más acciones de Marta Prueba"')
            ->assertSeeHtml('toggleBeta('.$target->id.')')
            ->assertSeeHtml('toggleFounder('.$target->id.')')
            ->assertSeeHtml('impersonate('.$target->id.')')
            ->assertSeeHtml('confirmDeleteUser('.$target->id.')')
            ->assertSee('Dar beta')
            ->assertSee('Conceder fundador')
            ->assertSee('Entrar como este usuario')
            ->assertSee('Eliminar usuario');

        $this->assertStringNotContainsString('Más acciones de '.$admin->name, $component->html());
    }

    public function test_inactive_users_cannot_be_impersonated_from_the_menu(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        $target = User::factory()->create(['role' => 'winery', 'email_verified_at' => now(), 'can_login' => false]);

        Livewire::actingAs($admin)->test(Index::class)
            ->assertDontSeeHtml('impersonate('.$target->id.')')
            ->assertSeeHtml('toggleBeta('.$target->id.')');
    }

    public function test_filters_are_behind_the_shared_filter_button_with_an_active_count(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);

        Livewire::actingAs($admin)->test(Index::class)
            ->assertSeeHtml("open-modal', 'user-filters'")
            ->assertViewHas('filterCount', 0)
            ->set('filterActive', '0')
            ->set('filterBeta', 'never')
            ->set('filterDateFrom', '2026-01-01')
            ->assertViewHas('filterCount', 3)
            ->set('search', 'algo')
            ->assertViewHas('filterCount', 3);
    }

    public function test_the_global_search_has_a_trigger_for_small_screens(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);

        Livewire::actingAs($admin)->test(\App\Livewire\Admin\GlobalSearch::class)
            ->assertSeeHtml('aria-label="Búsqueda global"')
            ->assertSeeHtml('lg:hidden')
            ->call('openModal')
            ->assertSet('open', true);
    }
}
