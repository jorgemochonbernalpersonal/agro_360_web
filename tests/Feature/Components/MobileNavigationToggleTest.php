<?php

namespace Tests\Feature\Components;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class MobileNavigationToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_menu_button_dispatches_the_event_the_drawer_listens_to(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'winery', 'email_verified_at' => now()]));

        $topBar = Blade::render('<x-top-bar />');
        $sidebar = Blade::render('<x-sidebar />');

        $this->assertStringContainsString("\$dispatch('mobile-nav-toggle')", $topBar);
        $this->assertStringContainsString('aria-controls="mobile-nav-drawer"', $topBar);
        $this->assertStringContainsString('@mobile-nav-toggle.window', $sidebar);
        $this->assertStringContainsString('id="mobile-nav-drawer"', $sidebar);
    }

    public function test_no_global_toggle_function_competes_with_the_drawer(): void
    {
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true);

        foreach ([
            resource_path('js/sidebar.js'),
            resource_path('views/components/sidebar.blade.php'),
            resource_path('views/components/top-bar.blade.php'),
            public_path('build/'.$manifest['resources/js/app.js']['file']),
        ] as $path) {
            $this->assertStringNotContainsString('toggleSidebar', file_get_contents($path), $path);
        }
    }
}
