<?php

namespace Tests\Feature\Links;

use App\Enums\LinkRequestStatus;
use App\Enums\LinkType;
use App\Models\LinkRequest;

class LinkRequestPolicyTest extends LinkTestCase
{
    public function test_view_is_for_the_parties_and_any_admin(): void
    {
        [$winery, $viticulturist, $request] = $this->request(LinkRequestStatus::Pending);

        $this->assertTrue($winery->can('view', $request));
        $this->assertTrue($viticulturist->can('view', $request));
        $this->assertTrue($this->makeUser('admin', ['is_readonly_admin' => true])->can('view', $request));
        $this->assertFalse($this->makeUser('winery')->can('view', $request));
    }

    public function test_only_the_target_responds_to_a_pending_request(): void
    {
        [$winery, $viticulturist, $request] = $this->request(LinkRequestStatus::Pending);

        $this->assertTrue($viticulturist->can('respond', $request));
        $this->assertFalse($winery->can('respond', $request));
        $this->assertFalse($this->makeUser('admin', ['is_readonly_admin' => false])->can('respond', $request));
        [, $other, $closed] = $this->request(LinkRequestStatus::Rejected);
        $this->assertFalse($other->can('respond', $closed));
    }

    public function test_only_the_requester_cancels_a_pending_request(): void
    {
        [$winery, $viticulturist, $request] = $this->request(LinkRequestStatus::Pending);

        $this->assertTrue($winery->can('cancel', $request));
        $this->assertFalse($viticulturist->can('cancel', $request));
    }

    public function test_revoke_matrix_on_an_accepted_link(): void
    {
        [$winery, $viticulturist, $request] = $this->request(LinkRequestStatus::Accepted);

        $this->assertTrue($winery->can('revoke', $request));
        $this->assertTrue($viticulturist->can('revoke', $request));
        $this->assertTrue($this->makeUser('admin', ['is_readonly_admin' => false])->can('revoke', $request));
        $this->assertFalse($this->makeUser('admin', ['is_readonly_admin' => true])->can('revoke', $request));
        $this->assertFalse($this->makeUser('winery')->can('revoke', $request));
        [$w, , $pending] = $this->request(LinkRequestStatus::Pending);
        $this->assertFalse($w->can('revoke', $pending));
    }

    private function request(LinkRequestStatus $status): array
    {
        $winery = $this->makeWinery();
        $viticulturist = $this->makeUser('viticulturist');
        $request = LinkRequest::create([
            'type' => LinkType::WineryViticulturistOwn, 'status' => $status,
            'requester_id' => $winery->id, 'target_id' => $viticulturist->id,
        ]);

        return [$winery, $viticulturist, $request];
    }
}
