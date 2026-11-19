<?php

namespace Tests\Feature\Winery\Viticulturists;

use App\Enums\LinkRequestStatus;
use App\Enums\LinkType;
use App\Livewire\Winery\Viticulturists\Invite;
use App\Models\AuditLog;
use App\Models\LinkRequest;
use App\Models\NotebookAccessRequest;
use App\Models\Plot;
use App\Models\User;
use App\Models\WineryViticulturist;
use App\Services\LinkRequestService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Livewire\Livewire;
use Mockery\MockInterface;
use PDOException;
use Tests\Feature\WineryTestCase;

/**
 * Camino C1 por solicitud en Livewire, con el interruptor
 * `links.enabled.winery_viticulturist_own` ENCENDIDO solo en estos tests.
 * El camino con el interruptor apagado lo fija InviteLinkCharacterizationTest.
 */
class InviteLinkRequestTest extends WineryTestCase
{
    private User $winery;

    protected function setUp(): void
    {
        parent::setUp();

        config(['links.enabled.winery_viticulturist_own' => true]);
        $this->winery = $this->makeWinery();
        $this->actingAs($this->winery);
    }

    public function test_link_creates_a_pending_request_instead_of_a_link(): void
    {
        $viticulturist = $this->realViticulturist(['name' => 'Rosa Vid']);

        Livewire::test(Invite::class)
            ->call('link', $viticulturist->id)
            ->assertDispatched('toast', type: 'success', message: 'Solicitud enviada a Rosa Vid. El vínculo se creará cuando la acepte.')
            ->assertRedirect(route('winery.viticulturists.index'));

        $request = LinkRequest::sole();
        $this->assertSame(LinkType::WineryViticulturistOwn, $request->type);
        $this->assertSame(LinkRequestStatus::Pending, $request->status);
        $this->assertSame($this->winery->id, $request->requester_id);
        $this->assertSame($viticulturist->id, $request->target_id);
        $this->assertNull($request->context_id);
        $this->assertSame('link_requested', AuditLog::where('auditable_type', LinkRequest::class)->sole()->event);
        $this->assertDatabaseCount('winery_viticulturist', 0);
    }

    public function test_a_pending_request_grants_no_access_to_profile_plots_or_notebook(): void
    {
        $viticulturist = $this->realViticulturist();
        $plot = Plot::factory()->forViticulturist($viticulturist)->create();

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $this->assertFalse($this->winery->fresh()->can('view', $plot));
        $this->get(route('winery.viticulturists.show', $viticulturist))->assertNotFound();
        $this->assertFalse(WineryViticulturist::where('viticulturist_id', $viticulturist->id)->exists());
        $this->assertSame(0, NotebookAccessRequest::count());
    }

    public function test_the_link_is_created_only_on_acceptance_and_keeps_the_notebook_closed(): void
    {
        $viticulturist = $this->realViticulturist();
        $plot = Plot::factory()->forViticulturist($viticulturist)->create();
        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $request = app(LinkRequestService::class)->accept(LinkRequest::sole(), $viticulturist);

        $row = WineryViticulturist::where('winery_id', $this->winery->id)->sole();
        $this->assertSame($request->id, $row->link_request_id);
        $this->assertSame(WineryViticulturist::SOURCE_OWN, $row->source);
        $this->assertFalse($row->notebook_access);
        $this->assertSame(0, NotebookAccessRequest::count());
        $this->assertTrue($this->winery->fresh()->can('view', $plot));
        $this->assertFalse($this->winery->fresh()->can('update', $plot));
        $this->get(route('winery.viticulturists.show', $viticulturist))->assertOk();
    }

    public function test_a_pending_request_neither_inherits_beta_nor_touches_the_row_without_winery(): void
    {
        $this->winery->update(['is_beta_user' => true, 'beta_ends_at' => now()->addDays(20)->endOfDay()]);
        $viticulturist = $this->realViticulturist(['is_beta_user' => false]);
        $existing = WineryViticulturist::create([
            'winery_id' => null,
            'viticulturist_id' => $viticulturist->id,
            'source' => WineryViticulturist::SOURCE_VITICULTURIST,
            'parent_viticulturist_id' => $this->realViticulturist()->id,
        ]);
        $before = $existing->fresh()->toArray();

        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        $this->assertSame(1, LinkRequest::pending()->count());
        $this->assertDatabaseCount('winery_viticulturist', 1);
        $this->assertSame($before, $existing->fresh()->toArray());
        $this->assertFalse((bool) $viticulturist->fresh()->is_beta_user);
    }

    public function test_existing_link_validations_still_apply_before_any_request(): void
    {
        $linkedHere = $this->realViticulturist();
        $this->linkRow($this->winery, $linkedHere);
        $linkedElsewhere = $this->realViticulturist();
        $this->linkRow($this->makeOtherWinery(), $linkedElsewhere);

        Livewire::test(Invite::class)
            ->call('link', $linkedHere->id)
            ->assertDispatched('toast', type: 'error', message: 'Este viticultor ya está vinculado a tu bodega.')
            ->call('link', $linkedElsewhere->id)
            ->assertDispatched('toast', type: 'error', message: 'Este viticultor ya está vinculado a otra bodega.')
            ->assertNoRedirect();

        $this->assertSame(0, LinkRequest::count());
    }

    public function test_ghosts_and_non_viticulturists_are_rejected_before_any_request(): void
    {
        $targets = [
            User::factory()->create(['role' => 'viticulturist', 'can_login' => false])->id,
            $this->makeOtherWinery()->id,
            999999,
        ];

        foreach ($targets as $id) {
            try {
                Livewire::test(Invite::class)->call('link', $id);
                $this->fail("Se esperaba ModelNotFoundException para el id {$id}.");
            } catch (ModelNotFoundException) {
                $this->assertSame(0, LinkRequest::count());
            }
        }
    }

    public function test_a_second_request_shows_the_service_error_and_creates_nothing(): void
    {
        $viticulturist = $this->realViticulturist();
        Livewire::test(Invite::class)->call('link', $viticulturist->id);

        Livewire::test(Invite::class)
            ->set('confirmingId', $viticulturist->id)
            ->call('link', $viticulturist->id)
            ->assertDispatched('toast', type: 'error', message: 'Ya existe una solicitud pendiente o rechazada recientemente.')
            ->assertNoRedirect()
            ->assertSet('confirmingId', null);

        $this->assertSame(1, LinkRequest::count());
        $this->assertDatabaseCount('winery_viticulturist', 0);
    }

    public function test_an_unexpected_infrastructure_failure_is_not_turned_into_a_toast(): void
    {
        $viticulturist = $this->realViticulturist();
        $failure = new QueryException('mariadb', 'insert into `link_requests` (`type`) values (?)', ['winery_viticulturist_own'],
            new PDOException('SQLSTATE[HY000] [2002] Connection refused'));
        $this->mock(LinkRequestService::class, fn (MockInterface $mock) => $mock->shouldReceive('request')->once()->andThrow($failure));

        try {
            Livewire::test(Invite::class)->call('link', $viticulturist->id);
            $this->fail('Un fallo técnico no debe capturarse como aviso funcional.');
        } catch (QueryException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertFalse(session()->has('error'));
        $this->assertSame(0, LinkRequest::count());
        $this->assertDatabaseCount('winery_viticulturist', 0);
    }

    public function test_the_producer_consumer_of_the_shared_component_also_sends_a_request(): void
    {
        $producer = User::factory()->producer()->create(['can_login' => true]);
        $viticulturist = $this->realViticulturist();

        Livewire::actingAs($producer)
            ->test(Invite::class)
            ->call('link', $viticulturist->id)
            ->assertRedirect(route('producer.viticulturists.index'));

        $this->assertSame($producer->id, LinkRequest::sole()->requester_id);
        $this->assertDatabaseCount('winery_viticulturist', 0);
    }

    private function realViticulturist(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['role' => 'viticulturist', 'can_login' => true], $attributes));
    }

    private function linkRow(User $winery, User $viticulturist): void
    {
        WineryViticulturist::create([
            'winery_id' => $winery->id,
            'viticulturist_id' => $viticulturist->id,
            'source' => WineryViticulturist::SOURCE_OWN,
            'assigned_by' => $winery->id,
        ]);
    }
}
