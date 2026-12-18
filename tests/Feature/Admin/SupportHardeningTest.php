<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Support\Index;
use App\Models\SecurityEvent;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SupportHardeningTest extends TestCase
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

    public function test_pressing_the_current_status_again_changes_nothing_and_logs_nothing(): void
    {
        $ticket = $this->ticket(['status' => 'resolved', 'resolved_at' => now()->subDays(3)]);
        $before = $ticket->fresh()->resolved_at;

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->call('changeStatus', 'resolved');

        $this->assertTrue($before->equalTo($ticket->fresh()->resolved_at));
        $this->assertSame(0, SecurityEvent::where('event', 'support_ticket_status_changed')->count());
    }

    public function test_a_real_status_change_still_logs_the_transition(): void
    {
        $ticket = $this->ticket();

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->call('changeStatus', 'in_progress');

        $event = SecurityEvent::where('event', 'support_ticket_status_changed')->first();
        $this->assertSame('open', $event->context['from_status']);
        $this->assertSame('in_progress', $event->context['to_status']);
    }

    public function test_closing_a_resolved_ticket_keeps_its_resolution_date(): void
    {
        $ticket = $this->ticket(['status' => 'resolved', 'resolved_at' => now()->subDays(2)]);
        $resolvedAt = $ticket->fresh()->resolved_at;

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->call('changeStatus', 'closed');

        $fresh = $ticket->fresh();
        $this->assertTrue($resolvedAt->equalTo($fresh->resolved_at));
        $this->assertNotNull($fresh->closed_at);
    }

    public function test_closing_an_open_ticket_directly_leaves_no_resolution_date(): void
    {
        $ticket = $this->ticket();

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->call('changeStatus', 'closed');

        $fresh = $ticket->fresh();
        $this->assertNull($fresh->resolved_at);
        $this->assertNotNull($fresh->closed_at);
    }

    public function test_deleting_the_open_ticket_with_a_string_id_closes_the_detail(): void
    {
        $ticket = $this->ticket();

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->call('deleteTicket', (string) $ticket->id)
            ->assertSet('selectedTicket', null);

        $this->assertNull(SupportTicket::find($ticket->id));
    }

    public function test_the_export_audit_records_every_active_filter_name(): void
    {
        $this->ticket(['type' => 'bug', 'priority' => 'urgent']);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('filterStatus', 'open')
            ->set('filterType', 'bug')
            ->set('filterPriority', 'urgent')
            ->call('exportCsv');

        $event = SecurityEvent::where('event', 'admin_csv_exported')->first();
        $this->assertEqualsCanonicalizing(['status', 'type', 'priority'], $event->context['filters']);
    }

    public function test_the_export_applies_type_priority_and_search_filters(): void
    {
        $this->ticket(['title' => 'Coincide uno', 'type' => 'bug', 'priority' => 'urgent']);
        $this->ticket(['title' => 'Otro tipo', 'type' => 'feature', 'priority' => 'urgent']);
        $this->ticket(['title' => 'Otra prioridad', 'type' => 'bug', 'priority' => 'low']);

        $component = Livewire::actingAs($this->admin)->test(Index::class)
            ->set('filterType', 'bug')
            ->set('filterPriority', 'urgent')
            ->set('search', 'Coincide')
            ->call('exportCsv');
        $csv = base64_decode($component->effects['download']['content']);

        $this->assertStringContainsString('Coincide uno', $csv);
        $this->assertStringNotContainsString('Otro tipo', $csv);
        $this->assertStringNotContainsString('Otra prioridad', $csv);
    }

    public function test_readonly_admin_cannot_add_comments(): void
    {
        $ticket = $this->ticket();
        $readonly = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true]);
        $readonly->forceFill(['is_readonly_admin' => true])->save();

        Livewire::actingAs($readonly)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->set('newComment', 'texto valido')
            ->call('addComment');

        $this->assertSame(0, SupportTicketComment::where('ticket_id', $ticket->id)->count());
    }

    public function test_internal_comments_are_persisted_as_internal(): void
    {
        $ticket = $this->ticket();

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->set('newComment', 'nota solo para el equipo')
            ->set('isInternal', true)
            ->call('addComment')
            ->assertSet('newComment', '');

        $comment = SupportTicketComment::where('ticket_id', $ticket->id)->first();
        $this->assertTrue((bool) $comment->is_internal);
        $this->assertSame($this->admin->id, $comment->user_id);
    }

    public function test_comment_validation_rejects_too_short_text(): void
    {
        $ticket = $this->ticket();

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->set('newComment', 'ab')
            ->call('addComment')
            ->assertHasErrors('newComment');

        $this->assertSame(0, SupportTicketComment::count());
    }

    public function test_actions_without_a_selected_ticket_are_refused_gracefully(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('changeStatus', 'closed')
            ->call('assignTicket', $this->admin->id)
            ->set('newComment', 'texto valido')
            ->call('addComment')
            ->assertHasNoErrors();

        $this->assertSame(0, SecurityEvent::where('event', 'like', 'support_ticket%')->count());
        $this->assertSame(0, SupportTicketComment::count());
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
