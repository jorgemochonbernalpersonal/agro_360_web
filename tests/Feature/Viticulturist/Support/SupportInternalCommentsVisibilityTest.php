<?php

namespace Tests\Feature\Viticulturist\Support;

use App\Http\Resources\Api\SupportTicketResource;
use App\Livewire\Viticulturist\Support\Index;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

/**
 * Fase 0 — comentarios internos de Support: `is_internal` está documentado como
 * "solo visible para admins", pero la vista del solicitante listaba todos los
 * comentarios del ticket. Política restrictiva: el solicitante solo ve los
 * públicos hasta que se confirmen otros roles autorizados.
 */
class SupportInternalCommentsVisibilityTest extends ViticulturistTestCase
{
    private const PUBLIC_TEXT = 'Respuesta pública para el usuario';

    private const INTERNAL_TEXT = 'Nota interna solo para el equipo';

    public function test_owner_sees_public_comments_but_not_internal_ones(): void
    {
        [$owner, $ticket] = $this->ticketWithMixedComments();
        $this->actingAs($owner);

        Livewire::test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->assertSee(self::PUBLIC_TEXT)
            ->assertDontSee(self::INTERNAL_TEXT);
    }

    public function test_internal_comments_stay_hidden_after_further_livewire_requests(): void
    {
        [$owner, $ticket] = $this->ticketWithMixedComments();
        $this->actingAs($owner);

        Livewire::test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->set('newComment', 'Gracias por la respuesta')
            ->call('addComment')
            ->assertSee('Gracias por la respuesta')
            ->assertSee(self::PUBLIC_TEXT)
            ->assertDontSee(self::INTERNAL_TEXT)
            ->set('search', 'x')
            ->assertDontSee(self::INTERNAL_TEXT);
    }

    public function test_owner_comment_is_still_stored_as_public(): void
    {
        [$owner, $ticket] = $this->ticketWithMixedComments();
        $this->actingAs($owner);

        Livewire::test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->set('newComment', 'Mi comentario')
            ->call('addComment');

        $this->assertDatabaseHas('support_ticket_comments', [
            'ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'comment' => 'Mi comentario',
            'is_internal' => false,
        ]);
    }

    public function test_api_resource_does_not_expose_comments(): void
    {
        [, $ticket] = $this->ticketWithMixedComments();

        $payload = (new SupportTicketResource($ticket->load('comments')))->toArray(new Request);

        $this->assertArrayNotHasKey('comments', $payload);
        $this->assertStringNotContainsString(self::INTERNAL_TEXT, json_encode($payload));
    }

    /** @return array{0: User, 1: SupportTicket} */
    private function ticketWithMixedComments(): array
    {
        $owner = $this->makeViticulturist();
        $staff = User::factory()->create(['role' => 'admin']);

        $ticket = SupportTicket::create([
            'user_id' => $owner->id,
            'title' => 'Incidencia con respuestas',
            'description' => 'Descripción de prueba',
            'type' => 'bug',
            'status' => 'in_progress',
            'priority' => 'medium',
        ]);

        $ticket->comments()->create([
            'user_id' => $staff->id,
            'comment' => self::PUBLIC_TEXT,
            'is_internal' => false,
        ]);
        $ticket->comments()->create([
            'user_id' => $staff->id,
            'comment' => self::INTERNAL_TEXT,
            'is_internal' => true,
        ]);

        return [$owner, $ticket];
    }
}
