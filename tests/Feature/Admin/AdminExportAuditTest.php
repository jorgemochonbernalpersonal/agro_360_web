<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\Leads\Index as LeadsIndex;
use App\Livewire\Admin\Plots\Index as PlotsIndex;
use App\Livewire\Admin\Subscriptions\Index as SubscriptionsIndex;
use App\Livewire\Admin\Support\Index as SupportIndex;
use App\Livewire\Admin\Users\Index as UsersIndex;
use App\Models\Plot;
use App\Models\SecurityEvent;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\ToolLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminExportAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
    }

    public static function exports(): array
    {
        return [
            'users' => [UsersIndex::class, 'exportCsv', 'users'],
            'dashboard' => [Dashboard::class, 'exportCsv', 'dashboard_users'],
            'plots' => [PlotsIndex::class, 'exportCsv', 'plots'],
            'subscriptions' => [SubscriptionsIndex::class, 'exportCsv', 'subscriptions'],
            'support' => [SupportIndex::class, 'exportCsv', 'support_tickets'],
            'leads' => [LeadsIndex::class, 'export', 'leads'],
        ];
    }

    #[DataProvider('exports')]
    public function test_each_export_records_actor_type_and_count_only(string $component, string $method, string $type): void
    {
        $owner = User::factory()->create(['role' => 'viticulturist', 'email' => 'secreto.titular@example.com', 'name' => 'Titular Secreto']);
        Plot::factory()->create(['name' => 'ParcelaPrivada', 'viticulturist_id' => $owner->id]);
        Subscription::factory()->create(['user_id' => $owner->id]);
        SupportTicket::create(['user_id' => $owner->id, 'title' => 'TituloPrivado', 'description' => 'd', 'type' => 'bug', 'status' => 'open']);
        ToolLead::create(['email' => 'lead.privado@example.com', 'name' => 'LeadPrivado', 'tool' => 'test-cuaderno-digital-2027', 'consented_at' => now(), 'context' => ['score' => 5]]);

        $this->export($component, $method);

        $event = $this->event();
        $this->assertSame($this->admin->id, $event->admin_id);
        $this->assertSame($type, $event->context['export_type']);
        $this->assertIsInt($event->context['record_count']);
        $this->assertGreaterThanOrEqual(1, $event->context['record_count']);

        $stored = json_encode($event->toArray());
        foreach (['secreto.titular@example.com', 'Titular Secreto', 'ParcelaPrivada', 'TituloPrivado', 'lead.privado@example.com', 'LeadPrivado'] as $personal) {
            $this->assertStringNotContainsString($personal, $stored);
        }
    }

    public function test_the_record_count_matches_the_filtered_rows(): void
    {
        User::factory()->count(2)->create(['role' => 'winery']);
        User::factory()->count(3)->create(['role' => 'viticulturist']);

        Livewire::actingAs($this->admin)->test(UsersIndex::class)
            ->set('currentTab', 'winery')
            ->call('exportCsv');

        $event = $this->event();
        $this->assertSame(2, $event->context['record_count']);
        $this->assertSame(['tab'], $event->context['filters']);
    }

    public function test_search_terms_are_never_stored_only_the_filter_names(): void
    {
        User::factory()->create(['role' => 'winery', 'email' => 'buscado@example.com']);

        Livewire::actingAs($this->admin)->test(UsersIndex::class)
            ->set('search', 'buscado@example.com')
            ->call('exportCsv');

        $event = $this->event();
        $this->assertSame(['search'], $event->context['filters']);
        $this->assertStringNotContainsString('buscado@example.com', json_encode($event->toArray()));
    }

    public function test_the_csv_protection_still_applies_while_auditing(): void
    {
        User::factory()->create(['name' => '=1+1', 'role' => 'winery']);

        $component = Livewire::actingAs($this->admin)->test(UsersIndex::class)->call('exportCsv');
        $download = $component->effects['download'];
        $csv = base64_decode($download['content']);

        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertSame(1, SecurityEvent::where('event', 'admin_csv_exported')->count());
    }

    private function export(string $component, string $method): void
    {
        $response = Livewire::actingAs($this->admin)->test($component)->call($method)->effects['download'] ?? null;

        $this->assertNotNull($response);
    }

    private function event(): SecurityEvent
    {
        $events = SecurityEvent::where('event', 'admin_csv_exported')->get();
        $this->assertCount(1, $events);

        return $events->first();
    }
}
