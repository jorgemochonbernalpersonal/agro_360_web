<?php

namespace Tests\Feature\Links;

use App\Enums\LinkRequestStatus;
use App\Enums\LinkType;
use App\Models\AuditLog;
use App\Models\Plot;
use App\Models\WineryViticulturist;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;

class LinkRequestRevokeTest extends LinkTestCase
{
    public function test_target_rejects_without_creating_a_link(): void
    {
        [, $viticulturist, $request] = $this->pending();

        $this->service()->reject($request, $viticulturist);

        $this->assertSame(LinkRequestStatus::Rejected, $request->fresh()->status);
        $this->assertSame(0, WineryViticulturist::count());
    }

    public function test_requester_cannot_reject_and_target_cannot_cancel(): void
    {
        [$winery, $viticulturist, $request] = $this->pending();

        try {
            $this->service()->reject($request, $winery);
            $this->fail();
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(AuthorizationException::class);
        $this->service()->cancel($request, $viticulturist);
    }

    public function test_requester_cancels_a_pending_request(): void
    {
        [$winery, , $request] = $this->pending();

        $this->service()->cancel($request, $winery);

        $this->assertSame(LinkRequestStatus::Cancelled, $request->fresh()->status);
    }

    public function test_either_party_can_revoke_and_history_and_data_are_kept(): void
    {
        foreach (['winery', 'viticulturist'] as $side) {
            [$winery, $viticulturist, $request] = $this->accepted();
            $plot = $this->makePlot($viticulturist);
            $actor = $side === 'winery' ? $winery : $viticulturist;

            $this->service()->revoke($request, $actor, 'Fin de la colaboración');

            $fresh = $request->fresh();
            $this->assertSame(LinkRequestStatus::Revoked, $fresh->status);
            $this->assertSame([$actor->id, false, 'Fin de la colaboración'], [$fresh->revoked_by, $fresh->revoked_by_admin, $fresh->revoke_reason]);
            $this->assertFalse(WineryViticulturist::where('link_request_id', $request->id)->exists());
            $this->assertFalse($winery->can('view', $plot));
            $this->assertTrue(Plot::whereKey($plot->id)->exists());
            $this->assertTrue(AuditLog::where('auditable_id', $request->id)->where('event', 'link_revoked')->exists());
        }
    }

    public function test_admin_revokes_only_with_a_reason(): void
    {
        [, , $request] = $this->accepted();
        $admin = $this->makeUser('admin', ['is_readonly_admin' => false]);

        try {
            $this->service()->revoke($request, $admin);
            $this->fail('El administrador necesita motivo.');
        } catch (RuntimeException) {
            $this->assertTrue($request->fresh()->isAccepted());
        }

        $this->service()->revoke($request, $admin, 'Solicitud del titular por soporte');

        $this->assertTrue($request->fresh()->revoked_by_admin);
    }

    public function test_readonly_admin_and_third_parties_cannot_revoke(): void
    {
        [, , $request] = $this->accepted();

        foreach ([$this->makeUser('admin', ['is_readonly_admin' => true]), $this->makeUser('winery'), $this->makeUser('viticulturist')] as $actor) {
            try {
                $this->service()->revoke($request, $actor, 'motivo');
                $this->fail('No debe poder revocar.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue($request->fresh()->isAccepted());
        $this->assertSame(1, WineryViticulturist::count());
    }

    public function test_only_an_accepted_link_can_be_revoked(): void
    {
        [$winery, , $request] = $this->pending();

        $this->expectException(AuthorizationException::class);

        $this->service()->revoke($request, $winery);
    }

    public function test_expire_marks_only_due_pending_requests(): void
    {
        [, , $request] = $this->pending();

        $this->assertFalse($this->service()->expire($request));

        $this->travel(31)->days();

        $this->assertTrue($this->service()->expire($request));
        $this->assertSame(LinkRequestStatus::Expired, $request->fresh()->status);
        $this->assertNull($request->fresh()->pending_flag);
    }

    private function accepted(): array
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $winery = $this->makeWinery();
        $viticulturist = $this->makeUser('viticulturist');
        $request = $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist);
        $this->service()->accept($request, $viticulturist);

        return [$winery, $viticulturist, $request->fresh()];
    }

    private function pending(): array
    {
        $this->enable(LinkType::WineryViticulturistOwn);
        $winery = $this->makeWinery();
        $viticulturist = $this->makeUser('viticulturist');

        return [$winery, $viticulturist, $this->service()->request(LinkType::WineryViticulturistOwn, $winery, $viticulturist)];
    }
}
