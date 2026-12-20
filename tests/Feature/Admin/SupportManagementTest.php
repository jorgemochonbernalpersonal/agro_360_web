<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Support\Index;
use App\Models\SecurityEvent;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SupportManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
        $this->owner = User::factory()->create(['role' => 'viticulturist']);
    }

    public function test_change_status_rejects_unknown_status_without_changes(): void
    {
        $ticket = $this->ticket();

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->call('changeStatus', 'archivado')
            ->assertHasNoErrors();

        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertSame(0, SecurityEvent::where('event', 'support_ticket_status_changed')->count());
    }

    public function test_resolving_and_closing_set_timestamps_and_log_once(): void
    {
        $ticket = $this->ticket();
        $component = Livewire::actingAs($this->admin)->test(Index::class)->call('selectTicket', $ticket->id);

        $component->call('changeStatus', 'resolved');
        $this->assertNotNull($ticket->fresh()->resolved_at);

        $component->call('changeStatus', 'closed');
        $this->assertNotNull($ticket->fresh()->closed_at);
        $this->assertSame(2, SecurityEvent::where('event', 'support_ticket_status_changed')->count());
    }

    public function test_reopening_clears_resolution_timestamps(): void
    {
        $ticket = $this->ticket(['status' => 'resolved', 'resolved_at' => now(), 'closed_at' => now()]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->call('changeStatus', 'in_progress');

        $fresh = $ticket->fresh();
        $this->assertSame('in_progress', $fresh->status);
        $this->assertNull($fresh->resolved_at);
        $this->assertNull($fresh->closed_at);
    }

    public function test_assign_rejects_non_admin_and_unknown_users(): void
    {
        $ticket = $this->ticket();
        $component = Livewire::actingAs($this->admin)->test(Index::class)->call('selectTicket', $ticket->id);

        $component->set('assignTo', $this->owner->id)->call('assignTicket');
        $this->assertNull($ticket->fresh()->assigned_to);

        $component->set('assignTo', 999999)->call('assignTicket');
        $this->assertNull($ticket->fresh()->assigned_to);
        $this->assertSame(0, SecurityEvent::where('event', 'support_ticket_assigned')->count());
    }

    public function test_assign_and_unassign_admin(): void
    {
        $ticket = $this->ticket();
        $component = Livewire::actingAs($this->admin)->test(Index::class)->call('selectTicket', $ticket->id);

        $component->set('assignTo', $this->admin->id)->call('assignTicket');
        $this->assertSame($this->admin->id, $ticket->fresh()->assigned_to);

        $component->set('assignTo', '')->call('assignTicket');
        $this->assertNull($ticket->fresh()->assigned_to);
    }

    public function test_read_only_admin_cannot_modify_tickets(): void
    {
        $readonly = User::factory()->create(['role' => 'admin', 'is_readonly_admin' => true, 'email_verified_at' => now(), 'can_login' => true]);
        $ticket = $this->ticket();

        Livewire::actingAs($readonly)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->call('changeStatus', 'closed')
            ->set('assignTo', $readonly->id)
            ->call('assignTicket')
            ->call('deleteTicket', $ticket->id);

        $fresh = $ticket->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('open', $fresh->status);
        $this->assertNull($fresh->assigned_to);
    }

    public function test_export_respects_active_filters(): void
    {
        $this->ticket(['title' => 'Abierto visible']);
        $this->ticket(['title' => 'Cerrado oculto', 'status' => 'closed']);

        $component = Livewire::actingAs($this->admin)->test(Index::class)
            ->set('filterStatus', 'open')
            ->call('exportCsv');
        $csv = base64_decode($component->effects['download']['content']);

        $this->assertStringContainsString('Abierto visible', $csv);
        $this->assertStringNotContainsString('Cerrado oculto', $csv);
    }

    public function test_delete_ticket_removes_it_and_logs(): void
    {
        $ticket = $this->ticket();

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->call('deleteTicket', $ticket->id)
            ->assertSet('selectedTicket', null);

        $this->assertNull(SupportTicket::find($ticket->id));
        $this->assertSame(1, SecurityEvent::where('event', 'support_ticket_deleted')->count());
    }

    private function ticket(array $attributes = []): SupportTicket
    {
        return SupportTicket::create(array_merge([
            'user_id' => $this->owner->id,
            'title' => 'Ticket sintetico',
            'description' => 'descripcion',
            'type' => 'bug',
            'status' => 'open',
        ], $attributes));
    }
}
