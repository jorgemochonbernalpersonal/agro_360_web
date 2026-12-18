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
}
