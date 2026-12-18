<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Catalogs\Index;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CatalogsManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
    }

    public function test_renders_each_catalog_tab(): void
    {
        foreach (['pest', 'grape_variety', 'machinery_type', 'container_type'] as $tab) {
            Livewire::actingAs($this->admin)
                ->test(Index::class)
                ->set('activeTab', $tab)
                ->assertStatus(200);
        }
    }

    public function test_unknown_tab_falls_back_to_the_first_catalog_instead_of_failing(): void
    {
        Livewire::actingAs($this->admin)
            ->test(Index::class)
            ->set('activeTab', 'no-existe')
            ->assertStatus(200)
            ->assertSet('activeTab', 'pest');
    }

    public function test_catalog_tabs_use_the_shared_component_and_ignore_unknown_tabs(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);

        Livewire::actingAs($admin)->test(Index::class)
            ->assertSeeHtml('overflow-x-auto')
            ->assertSeeHtml("switchTab('grape_variety')")
            ->call('switchTab', 'grape_variety')
            ->assertSet('activeTab', 'grape_variety')
            ->call('switchTab', 'no-existe')
            ->assertSet('activeTab', 'grape_variety');
    }
}
