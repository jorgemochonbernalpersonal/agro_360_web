<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Dashboard;
use App\Models\Plot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardMetricsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'last_login_at' => null]);
    }

    public function test_activation_funnel_counts(): void
    {
        $withAll = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'last_login_at' => now()->subDays(2)]);
        $withPlotOnly = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'last_login_at' => now()->subDays(90)]);
        User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => null, 'last_login_at' => null]);

        $plotA = Plot::factory()->create(['viticulturist_id' => $withAll->id]);
        Plot::factory()->create(['viticulturist_id' => $withAll->id]);
        Plot::factory()->create(['viticulturist_id' => $withPlotOnly->id]);
        $this->activity($plotA, now()->toDateString());
        $this->activity($plotA, now()->subDay()->toDateString());

        $funnel = Livewire::actingAs($this->admin)->test(Dashboard::class)->viewData('activationFunnel');

        $this->assertSame([4, 3, 2, 1, 1], array_column($funnel, 'count'));
        $this->assertEquals([100, 75, 50, 25, 25], array_column($funnel, 'pct'));
    }

    public function test_activity_heatmap_counts_per_day(): void
    {
        $owner = User::factory()->create(['role' => 'viticulturist']);
        $plot = Plot::factory()->create(['viticulturist_id' => $owner->id]);
        $this->activity($plot, now()->toDateString());
        $this->activity($plot, now()->toDateString());
        $this->activity($plot, now()->subDays(3)->toDateString());
        $this->activity($plot, now()->subWeeks(60)->toDateString());

        $heatmap = Livewire::actingAs($this->admin)->test(Dashboard::class)->viewData('activityHeatmap');

        $byDate = collect($heatmap['grid'])->flatten(1)->pluck('count', 'date');
        $this->assertSame(2, $byDate[now()->toDateString()]);
        $this->assertSame(1, $byDate[now()->subDays(3)->toDateString()]);
        $this->assertSame(2, $heatmap['max']);
        $this->assertSame(3, $byDate->sum());
    }

    public function test_users_by_role_card_lists_every_role_so_the_parts_add_up_to_the_total(): void
    {
        foreach (['viticulturist' => 2, 'winery' => 3, 'supervisor' => 4, 'producer' => 5] as $role => $n) {
            User::factory()->count($n)->create(['role' => $role, 'email_verified_at' => now()]);
        }

        $component = Livewire::actingAs($this->admin)->test(Dashboard::class);

        $byRole = $component->viewData('stats')['users']['by_role'];
        $this->assertSame(5, $byRole['producer']);
        $this->assertSame(15, array_sum($byRole));
        $component->assertSeeHtmlInOrder(['Productores', '<span class="font-semibold text-zinc-900">5</span>']);
    }

    public function test_orphaned_plots_and_geo_distribution(): void
    {
        $active = User::factory()->create(['role' => 'viticulturist', 'can_login' => true]);
        $blocked = User::factory()->create(['role' => 'viticulturist', 'can_login' => false]);
        Plot::factory()->create(['viticulturist_id' => $active->id]);
        Plot::factory()->create(['viticulturist_id' => $blocked->id]);

        $component = Livewire::actingAs($this->admin)->test(Dashboard::class);

        $this->assertSame(1, $component->viewData('orphanedPlots'));
        $this->assertIsArray($component->viewData('geoDistribution'));
    }

    private function activity(Plot $plot, string $date): void
    {
        DB::table('agricultural_activities')->insert([
            'plot_id' => $plot->id,
            'viticulturist_id' => $plot->viticulturist_id,
            'activity_type' => 'cultural',
            'activity_date' => $date,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
