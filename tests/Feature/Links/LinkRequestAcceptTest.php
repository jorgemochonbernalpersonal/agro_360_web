<?php

namespace Tests\Feature\Links;

use App\Enums\LinkRequestStatus;
use App\Enums\LinkType;
use App\Exceptions\LinkRequestException;
use App\Models\LinkRequest;
use App\Models\SupervisorViticulturist;
use App\Models\SupervisorWinery;
use App\Models\WineryViticulturist;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;

class LinkRequestAcceptTest extends LinkTestCase
{
    public function test_accepting_supervisor_winery_creates_exactly_one_link(): void
    {
        $this->enable(LinkType::SupervisorWinery);
        $supervisor = $this->makeSupervisor();
        $winery = $this->makeWinery();
        $request = $this->service()->request(LinkType::SupervisorWinery, $supervisor, $winery);

        $this->service()->accept($request, $winery);

        $link = SupervisorWinery::sole();
        $this->assertSame([$supervisor->id, $winery->id, $request->id], [$link->supervisor_id, $link->winery_id, $link->link_request_id]);
        $this->assertSame(LinkRequestStatus::Accepted, $request->fresh()->status);
        $this->assertNull($request->fresh()->pending_flag);
    }

    public function test_accepting_supervisor_viticulturist_does_not_open_the_notebook(): void
    {
        $this->enable(LinkType::SupervisorViticulturist);
        $supervisor = $this->makeSupervisor();
        $viticulturist = $this->makeUser('viticulturist');
        $request = $this->service()->request(LinkType::SupervisorViticulturist, $supervisor, $viticulturist);

        $this->service()->accept($request, $viticulturist);

        $link = SupervisorViticulturist::sole();
        $this->assertFalse($link->notebook_access);
        $this->assertSame($request->id, $link->link_request_id);
    }

    public function test_accepting_winery_viticulturist_creates_an_own_link_without_notebook_access(): void
    {
        [$winery, $viticulturist, $request] = $this->pendingOwn();
        $plot = $this->makePlot($viticulturist);
        $this->assertFalse($winery->can('view', $plot));

        $this->service()->accept($request, $viticulturist);

        $link = WineryViticulturist::sole();
        $this->assertSame(WineryViticulturist::SOURCE_OWN, $link->source);
        $this->assertFalse($link->notebook_access);
        $this->assertSame($request->id, $link->link_request_id);
        $this->assertTrue($winery->can('view', $plot));
    }

    public function test_accepting_do_assignment_creates_a_supervisor_sourced_link(): void
    {
        $this->enable(LinkType::WineryViticulturistDo);
        [$supervisor, $winery] = $this->makeSupervisorWithWinery();
        $viticulturist = $this->makeViticulturistForSupervisor($supervisor);
        $request = $this->service()->request(LinkType::WineryViticulturistDo, $supervisor, $viticulturist, $winery);

        $this->service()->accept($request, $viticulturist);

        $link = WineryViticulturist::sole();
        $this->assertSame([$winery->id, WineryViticulturist::SOURCE_SUPERVISOR, $supervisor->id], [$link->winery_id, $link->source, $link->supervisor_id]);
    }

    public function test_accepting_pool_pull_creates_a_supervisor_sourced_link(): void
    {
        $this->enable(LinkType::WineryViticulturistPool);
        [$supervisor, $winery] = $this->makeSupervisorWithWinery();
        $viticulturist = $this->makeViticulturistForSupervisor($supervisor);
        $request = $this->service()->request(LinkType::WineryViticulturistPool, $winery, $viticulturist, $supervisor);

        $this->service()->accept($request, $viticulturist);

        $link = WineryViticulturist::sole();
        $this->assertSame([$winery->id, WineryViticulturist::SOURCE_SUPERVISOR, $supervisor->id], [$link->winery_id, $link->source, $link->supervisor_id]);
    }

    public function test_accepting_viticulturist_link_creates_a_wineryless_child_link(): void
    {
        $this->enable(LinkType::ViticulturistViticulturist);
        $parent = $this->makeUser('viticulturist');
        $child = $this->makeUser('viticulturist');
        $request = $this->service()->request(LinkType::ViticulturistViticulturist, $parent, $child);

        $this->service()->accept($request, $child);

        $link = WineryViticulturist::sole();
        $this->assertNull($link->winery_id);
        $this->assertSame([WineryViticulturist::SOURCE_VITICULTURIST, $parent->id], [$link->source, $link->parent_viticulturist_id]);
    }

    public function test_only_the_target_can_accept(): void
    {
        [$winery, , $request] = $this->pendingOwn();

        foreach ([$winery, $this->makeUser('viticulturist'), $this->makeUser('admin'), $this->makeSupervisor()] as $actor) {
            try {
                $this->service()->accept($request, $actor);
                $this->fail('Solo el titular puede aceptar.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, WineryViticulturist::count());
    }

    public function test_expired_request_cannot_be_accepted_and_is_marked_expired(): void
    {
        [, $viticulturist, $request] = $this->pendingOwn();
        $this->travel(31)->days();

        try {
            $this->service()->accept($request, $viticulturist);
            $this->fail('Una solicitud caducada no puede aceptarse.');
        } catch (RuntimeException) {
            $this->assertSame(LinkRequestStatus::Expired, $request->fresh()->status);
            $this->assertSame(0, WineryViticulturist::count());
        }
    }

    public function test_accepting_twice_creates_a_single_link(): void
    {
        [, $viticulturist, $request] = $this->pendingOwn();
        $this->service()->accept($request, $viticulturist);

        try {
            $this->service()->accept($request->fresh(), $viticulturist);
        } catch (AuthorizationException|RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, WineryViticulturist::count());
    }

    public function test_acceptance_revalidates_an_existing_link_and_the_switch(): void
    {
        [$winery, $viticulturist, $request] = $this->pendingOwn();
        WineryViticulturist::create([
            'winery_id' => $winery->id, 'viticulturist_id' => $viticulturist->id,
            'assigned_by' => $winery->id, 'source' => WineryViticulturist::SOURCE_OWN,
        ]);

        try {
            $this->service()->accept($request, $viticulturist);
            $this->fail('Debió detectar el vínculo existente.');
        } catch (RuntimeException) {
            $this->assertSame(1, WineryViticulturist::count());
            $this->assertNull(WineryViticulturist::sole()->link_request_id);
        }

        config(['links.enabled.winery_viticulturist_own' => false]);
        $this->expectException(RuntimeException::class);
        $this->service()->accept($request, $viticulturist);
    }

    public function test_accepting_c1_is_refused_when_the_viticulturist_joined_another_winery_meanwhile(): void
    {
        [, $viticulturist, $request] = $this->pendingOwn();
        $otherWinery = $this->makeWinery();
        $this->service()->accept($this->service()->request(LinkType::WineryViticulturistOwn, $otherWinery, $viticulturist), $viticulturist);

        try {
            $this->service()->accept($request, $viticulturist);
            $this->fail('Una solicitud no puede conceder un segundo vínculo con otra bodega.');
        } catch (LinkRequestException $e) {
            $this->assertSame('Este viticultor ya está vinculado a otra bodega.', $e->getMessage());
        }

        $this->assertSame([$otherWinery->id], WineryViticulturist::pluck('winery_id')->all());
        $this->assertSame(LinkRequestStatus::Pending, $request->fresh()->status);
    }

    public function test_request_model_never_stores_two_pending_for_the_same_pair(): void
    {
        [$winery, $viticulturist] = $this->pendingOwn();

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);

        LinkRequest::create([
            'type' => LinkType::WineryViticulturistOwn, 'status' => LinkRequestStatus::Pending,
            'requester_id' => $winery->id, 'target_id' => $viticulturist->id,
        ]);
    }

    private function pendingOwn(): array
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $winery = $this->makeWinery();
        $viticulturist = $this->makeUser('viticulturist');
        $request = $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);

        return [$winery, $viticulturist, $request];
    }
}
