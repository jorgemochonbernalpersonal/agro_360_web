<?php

namespace Tests\Feature\Links;

use App\Enums\LinkRequestStatus;
use App\Enums\LinkType;
use App\Exceptions\LinkRequestException;
use App\Models\AuditLog;
use App\Models\LinkRequest;
use App\Models\WineryViticulturist;
use RuntimeException;

class LinkRequestRequestTest extends LinkTestCase
{
    public function test_request_is_refused_while_the_type_switch_is_off(): void
    {
        $this->expectException(RuntimeException::class);

        $this->service()->request(LinkType::WineryViticulturistOwn, $this->makeWinery(), $this->makeUser('viticulturist'));
    }

    public function test_pending_request_grants_no_access_and_creates_no_link(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $winery = $this->makeWinery();
        $viticulturist = $this->makeUser('viticulturist');
        $plot = $this->makePlot($viticulturist);

        $request = $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist, message: 'Hola');

        $this->assertSame(LinkRequestStatus::Pending, $request->status);
        $this->assertSame(1, $request->pending_flag);
        $this->assertSame(0, WineryViticulturist::count());
        $this->assertFalse($winery->can('view', $plot));
        $this->assertTrue($request->expires_at->between(now()->addDays(29), now()->addDays(31)));
    }

    public function test_request_is_audited(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $winery = $this->makeWinery();

        $request = $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $this->makeUser('viticulturist'));

        $log = AuditLog::where('auditable_type', LinkRequest::class)->where('auditable_id', $request->id)->sole();
        $this->assertSame('link_requested', $log->event);
        $this->assertSame($winery->id, $log->user_id);
        $this->assertSame('winery_viticulturist_own', $log->metadata['type']);
    }

    public function test_duplicate_pending_request_is_refused(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $winery = $this->makeWinery();
        $viticulturist = $this->makeUser('viticulturist');
        $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);

        $this->expectException(RuntimeException::class);

        $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);
    }

    public function test_request_is_refused_when_already_linked(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $winery = $this->makeWinery();
        $viticulturist = $this->makeOwnViticulturist($winery);

        $this->expectException(RuntimeException::class);

        $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);
    }

    public function test_request_is_refused_by_the_service_when_the_viticulturist_is_linked_to_another_winery(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $requester = $this->makeWinery();
        $viticulturist = $this->makeOwnViticulturist($this->makeWinery());
        $existingLink = WineryViticulturist::sole()->getAttributes();
        $audits = AuditLog::count();

        try {
            $this->service()->request(LinkType::WineryViticulturistOwn, $requester, $viticulturist);
            $this->fail('Debió rechazar la solicitud de una segunda bodega.');
        } catch (LinkRequestException $e) {
            $this->assertSame('Este viticultor ya está vinculado a otra bodega.', $e->getMessage());
        }

        $this->assertSame(0, LinkRequest::count());
        $this->assertSame($existingLink, WineryViticulturist::sole()->getAttributes());
        $this->assertSame($audits, AuditLog::count());
    }

    public function test_resend_after_rejection_waits_for_the_cooldown(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $winery = $this->makeWinery();
        $viticulturist = $this->makeUser('viticulturist');
        $request = $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);
        $this->service()->reject($request, $viticulturist);

        try {
            $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);
            $this->fail('Debió rechazar el reenvío durante la espera.');
        } catch (RuntimeException) {
            $this->assertSame(1, LinkRequest::count());
        }

        $this->travel(31)->days();
        $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);

        $this->assertSame(2, LinkRequest::count());
    }

    public function test_resend_after_cancellation_is_immediate(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $winery = $this->makeWinery();
        $viticulturist = $this->makeUser('viticulturist');
        $request = $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);
        $this->service()->cancel($request, $winery);

        $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);

        $this->assertSame(2, LinkRequest::count());
    }

    public function test_texts_longer_than_the_column_are_refused_before_writing(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);

        try {
            $this->service()->request(LinkType::WineryViticulturistOwn, $this->makeWinery(), $this->makeUser('viticulturist'), message: str_repeat('a', 501));
            $this->fail('Debió rechazar un mensaje de más de 500 caracteres.');
        } catch (RuntimeException) {
            $this->assertSame(0, LinkRequest::count());
        }
    }

    public function test_ghost_target_cannot_be_asked_to_consent(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);

        $this->expectException(RuntimeException::class);

        $this->service()->request(LinkType::WineryViticulturistOwn, $this->makeWinery(), $this->makeUser('viticulturist', ['can_login' => false]));
    }

    public function test_self_request_and_wrong_roles_are_refused(): void
    {
        $this->enable(LinkType::SupervisorWinery, LinkType::WineryViticulturistOwn);
        $viticulturist = $this->makeUser('viticulturist');
        $winery = $this->makeWinery();

        foreach ([
            [LinkType::SupervisorWinery, $viticulturist, $winery],
            [LinkType::SupervisorWinery, $this->makeSupervisor(), $viticulturist],
            [LinkType::WineryViticulturistOwn, $viticulturist, $viticulturist],
            [LinkType::WineryViticulturistOwn, $winery, $this->makeSupervisor()],
        ] as [$type, $requester, $target]) {
            try {
                $this->service()->request($type, $requester, $target);
                $this->fail("Debió rechazar {$type->value}.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, LinkRequest::count());
    }

    public function test_producer_can_act_on_both_sides(): void
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $producer = $this->makeUser('producer');

        $asWinery = $this->service()->request(LinkType::WineryViticulturistOwn, $producer, $this->makeUser('viticulturist'));
        $asViticulturist = $this->service()->request(LinkType::WineryViticulturistOwn, $this->makeWinery(), $producer);

        $this->assertSame($producer->id, $asWinery->requester_id);
        $this->assertSame($producer->id, $asViticulturist->target_id);
    }

    public function test_pool_types_require_a_valid_context(): void
    {
        $this->enable(LinkType::WineryViticulturistDo, LinkType::WineryViticulturistPool);
        $supervisor = $this->makeSupervisor();
        $winery = $this->makeWinery();
        $viticulturist = $this->makeViticulturistForSupervisor($supervisor);

        foreach ([
            [LinkType::WineryViticulturistDo, $supervisor, $viticulturist, null],
            [LinkType::WineryViticulturistDo, $supervisor, $viticulturist, $winery],
            [LinkType::WineryViticulturistPool, $winery, $viticulturist, $supervisor],
        ] as [$type, $requester, $target, $context]) {
            try {
                $this->service()->request($type, $requester, $target, $context);
                $this->fail("Debió rechazar {$type->value} sin supervisión de la bodega.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
