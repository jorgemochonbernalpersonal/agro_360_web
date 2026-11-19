<?php

namespace Tests\Feature\Viticulturist\Support;

use App\Livewire\Viticulturist\Support\Index;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

/**
 * Fase 0 — S-1: `Index::selectTicket($ticketId)` es una acción pública de
 * Livewire (invocable desde el cliente con cualquier id) y cargaba el ticket
 * sin acotarlo al usuario autenticado. Con `addComment()` además permitía
 * escribir en tickets ajenos.
 */
class SupportTicketOwnershipTest extends ViticulturistTestCase
{
    public function test_user_can_open_own_ticket(): void
    {
        $owner = $this->makeViticulturist();
        $ticket = $this->makeTicket($owner, 'Mi incidencia');

        $this->actingAs($owner);

        Livewire::test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->assertSet('selectedTicket.id', $ticket->id);
    }

    public function test_user_can_comment_on_own_ticket(): void
    {
        $owner = $this->makeViticulturist();
        $ticket = $this->makeTicket($owner, 'Mi incidencia');

        $this->actingAs($owner);

        Livewire::test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->set('newComment', 'Comentario legítimo')
            ->call('addComment')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('support_ticket_comments', [
            'ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'comment' => 'Comentario legítimo',
        ]);
    }

    public function test_producer_can_open_own_ticket(): void
    {
        $producer = User::factory()->create([
            'role' => 'producer',
            'email_verified_at' => now(),
        ]);
        $ticket = $this->makeTicket($producer, 'Incidencia del productor');

        $this->actingAs($producer);

        Livewire::test(Index::class)
            ->call('selectTicket', $ticket->id)
            ->assertSet('selectedTicket.id', $ticket->id);
    }

    public function test_user_cannot_open_another_users_ticket(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();
        $foreign = $this->makeTicket($victim, 'Datos privados de la víctima');

        $this->actingAs($attacker);

        $this->expectException(ModelNotFoundException::class);

        Livewire::test(Index::class)->call('selectTicket', $foreign->id);
    }

    public function test_foreign_ticket_never_ends_up_selected_nor_rendered(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();
        $foreign = $this->makeTicket($victim, 'Datos privados de la víctima');

        $this->actingAs($attacker);

        $component = Livewire::test(Index::class);

        try {
            $component->call('selectTicket', $foreign->id);
        } catch (ModelNotFoundException) {
            // Comportamiento esperado: el ticket ajeno no existe para el atacante.
        }

        $component->assertSet('selectedTicket', null)
            ->assertDontSee('Datos privados de la víctima');
    }

    public function test_user_cannot_comment_on_another_users_ticket(): void
    {
        $attacker = $this->makeViticulturist();
        $victim = $this->makeViticulturist();
        $foreign = $this->makeTicket($victim, 'Datos privados de la víctima');

        $this->actingAs($attacker);

        $component = Livewire::test(Index::class);

        try {
            $component->call('selectTicket', $foreign->id)
                ->set('newComment', 'Comentario del atacante')
                ->call('addComment');
        } catch (ModelNotFoundException) {
            // Comportamiento esperado.
        }

        $this->assertDatabaseMissing('support_ticket_comments', [
            'ticket_id' => $foreign->id,
            'comment' => 'Comentario del atacante',
        ]);
    }

    private function makeTicket(User $user, string $title): SupportTicket
    {
        return SupportTicket::create([
            'user_id' => $user->id,
            'title' => $title,
            'description' => 'Descripción de prueba',
            'type' => 'bug',
            'status' => 'open',
            'priority' => 'medium',
        ]);
    }
}
