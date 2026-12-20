<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\SecurityLog\Index;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
    }

    public function test_only_admins_can_open_the_log(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true]))
            ->get(route('admin.security-log.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.security-log.index'))->assertOk();
    }

    public function test_default_window_is_the_last_seven_days(): void
    {
        $this->event('evento_reciente', ['created_at' => now()->subDays(2)]);
        $this->event('evento_antiguo', ['created_at' => now()->subDays(20)]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertSee('evento_reciente')
            ->assertDontSee('evento_antiguo')
            ->assertViewHas('stats', fn ($s) => $s['total'] === 1);
    }

    public function test_level_event_and_search_filters_narrow_the_list(): void
    {
        $this->event('login_failed', ['level' => 'warning', 'email' => 'victima@example.com', 'ip' => '10.0.0.5']);
        $this->event('admin_csv_exported', ['level' => 'info', 'email' => 'otro@example.com', 'ip' => '10.0.0.9']);
        $this->event('account_locked', ['level' => 'alert', 'email' => 'bloqueado@example.com']);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('filterLevel', 'warning')
            ->assertSee('mensaje de login_failed')->assertDontSee('mensaje de admin_csv_exported')->assertDontSee('mensaje de account_locked')
            ->set('filterLevel', '')
            ->set('filterEvent', 'csv')
            ->assertSee('mensaje de admin_csv_exported')->assertDontSee('mensaje de login_failed')
            ->set('filterEvent', '')
            ->set('search', '10.0.0.5')
            ->assertSee('mensaje de login_failed')->assertDontSee('mensaje de admin_csv_exported')
            ->set('search', 'bloqueado@')
            ->assertSee('mensaje de account_locked')->assertDontSee('mensaje de login_failed');
    }

    public function test_stats_classify_levels(): void
    {
        $this->event('a', ['level' => 'info']);
        $this->event('b', ['level' => 'notice']);
        $this->event('c', ['level' => 'warning']);
        $this->event('d', ['level' => 'error']);
        $this->event('e', ['level' => 'critical']);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertViewHas('stats', fn ($s) => $s === ['total' => 5, 'info' => 1, 'warnings' => 2, 'alerts' => 2]);
    }

    public function test_date_range_is_inclusive_and_reset_restores_defaults(): void
    {
        $this->event('dia_concreto', ['created_at' => '2026-03-10 23:30:00']);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('filterDateFrom', '2026-03-10')
            ->set('filterDateTo', '2026-03-10')
            ->assertSee('dia_concreto')
            ->set('filterLevel', 'alert')
            ->call('resetFilters')
            ->assertSet('filterLevel', '')
            ->assertSet('filterDateTo', now()->format('Y-m-d'))
            ->assertDontSee('dia_concreto');
    }

    public function test_pagination_is_fifty_per_page(): void
    {
        foreach (range(1, 55) as $i) {
            $this->event("evento_{$i}");
        }

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertViewHas('entries', fn ($e) => $e->perPage() === 50 && $e->total() === 55);
    }

    public function test_api_requires_an_admin_token(): void
    {
        $this->getJson('/api/v1/admin/security-log')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['role' => 'winery', 'email_verified_at' => now(), 'can_login' => true]), ['*']);
        $this->getJson('/api/v1/admin/security-log')->assertForbidden();
    }

    public function test_api_filters_by_level_event_user_and_search(): void
    {
        $target = User::factory()->create();
        $this->event('login_failed', ['level' => 'warning', 'user_id' => $target->id, 'email' => 'x@example.com']);
        $this->event('otro', ['level' => 'info', 'ip' => '192.168.1.1']);
        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson('/api/v1/admin/security-log?level=warning')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.event', 'login_failed');
        $this->getJson('/api/v1/admin/security-log?event=otro')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/security-log?user_id={$target->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/security-log?search=192.168')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.event', 'otro');
    }

    public function test_api_date_only_to_filter_includes_the_whole_day_like_the_web(): void
    {
        $this->event('mismo_dia', ['created_at' => '2026-05-04 15:00:00']);
        $this->event('dia_siguiente', ['created_at' => '2026-05-05 09:00:00']);
        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson('/api/v1/admin/security-log?from=2026-05-04&to=2026-05-04')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.event', 'mismo_dia');
    }

    public function test_api_to_filter_with_a_time_keeps_its_precision(): void
    {
        $this->event('temprano', ['created_at' => '2026-05-04 08:00:00']);
        $this->event('tarde', ['created_at' => '2026-05-04 18:00:00']);
        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson('/api/v1/admin/security-log?to='.urlencode('2026-05-04 12:00:00'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.event', 'temprano');
    }

    private function event(string $name, array $attributes = []): SecurityEvent
    {
        return SecurityEvent::create(array_merge([
            'level' => 'info',
            'event' => $name,
            'message' => "mensaje de {$name}",
            'created_at' => now(),
        ], $attributes));
    }
}
