<?php

namespace Tests\Feature\Api\Winery;

use App\Enums\LinkType;
use App\Models\AuditLog;
use App\Models\LinkRequest;
use App\Models\NotebookAccessRequest;
use App\Models\Plot;
use App\Models\User;
use App\Models\WineryViticulturist;
use App\Services\LinkRequestService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use PDOException;
use Tests\TestCase;

/**
 * Camino C1 por solicitud en `POST /api/v1/winery/viticulturists/link`, con el interruptor
 * `links.enabled.winery_viticulturist_own` ENCENDIDO solo en estos tests.
 * El camino apagado (201) lo fija ViticulturistLinkCharacterizationTest.
 */
class ViticulturistLinkRequestTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/winery/viticulturists/link';

    private User $winery;

    protected function setUp(): void
    {
        parent::setUp();

        config(['links.enabled.winery_viticulturist_own' => true]);
        $this->winery = User::factory()->winery()->create(['can_login' => true, 'is_beta_user' => true]);
    }

    public function test_link_returns_202_with_the_pending_request_schema(): void
    {
        $viticulturist = $this->realViticulturist(['email' => 'rosa@example.com']);

        $response = $this->link($viticulturist)->assertStatus(202);

        $request = LinkRequest::sole();
        $response->assertExactJson([
            'message' => 'Solicitud enviada a Rosa Vid. El vínculo se creará cuando la acepte.',
            'data' => [
                'id' => $viticulturist->id,
                'name' => 'Rosa Vid',
                'link_status' => 'pending',
                'link_request' => [
                    'id' => $request->id,
                    'status' => 'pending',
                    'requested_at' => $request->created_at->toIso8601String(),
                    'expires_at' => $request->expires_at->toIso8601String(),
                ],
            ],
        ]);
        $this->assertSame(LinkType::WineryViticulturistOwn, $request->type);
        $this->assertSame([$this->winery->id, $viticulturist->id], [$request->requester_id, $request->target_id]);
        $this->assertSame('link_requested', AuditLog::where('auditable_type', LinkRequest::class)->sole()->event);
        $this->assertDatabaseCount('winery_viticulturist', 0);
        $this->assertSame(0, NotebookAccessRequest::count());
    }

    public function test_a_pending_request_grants_no_access_to_profile_plots_or_notebook(): void
    {
        $viticulturist = $this->realViticulturist();
        $plot = Plot::factory()->forViticulturist($viticulturist)->create();

        $this->link($viticulturist)->assertStatus(202);

        $api = $this->api($this->winery);
        $this->assertNotContains($viticulturist->id, $api->getJson('/api/v1/winery/viticulturists')->assertOk()->json('data.*.id'));
        $api->getJson("/api/v1/winery/viticulturists/{$viticulturist->id}")->assertNotFound();
        $api->getJson("/api/v1/winery/plots/{$plot->id}")->assertNotFound();
        $api->getJson("/api/v1/winery/plots/{$plot->id}/notebook")->assertNotFound();
        $this->assertFalse($this->winery->fresh()->can('view', $plot));
        $this->assertDatabaseCount('winery_viticulturist', 0);
        $this->assertSame(0, NotebookAccessRequest::count());
    }

    public function test_acceptance_creates_a_read_only_link_and_keeps_the_notebook_closed(): void
    {
        $viticulturist = $this->realViticulturist();
        $plot = Plot::factory()->forViticulturist($viticulturist)->create();
        $this->link($viticulturist)->assertStatus(202);

        $request = app(LinkRequestService::class)->accept(LinkRequest::sole(), $viticulturist);

        $row = WineryViticulturist::where('winery_id', $this->winery->id)->sole();
        $this->assertSame([$request->id, WineryViticulturist::SOURCE_OWN, false], [$row->link_request_id, $row->source, $row->notebook_access]);
        $api = $this->api($this->winery);
        $api->getJson("/api/v1/winery/viticulturists/{$viticulturist->id}")->assertOk()->assertJsonPath('data.notebook_access', false);
        // La API de parcelas exige además el consentimiento del cuaderno (diferencia web/API, doc 13 §10).
        $api->getJson("/api/v1/winery/plots/{$plot->id}")->assertNotFound();
        $this->assertTrue($this->winery->fresh()->can('view', $plot));
        $this->assertFalse($this->winery->fresh()->can('update', $plot));
        $this->assertSame(0, NotebookAccessRequest::count());
    }

    public function test_existing_validations_run_before_any_request(): void
    {
        $linkedHere = $this->realViticulturist();
        $this->linkRow($this->winery, $linkedHere);
        $ghost = User::factory()->viticulturist()->create(['can_login' => false]);

        $this->api($this->winery)->postJson(self::URL, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['viticulturist_id']);
        $this->link($ghost)->assertNotFound();
        $this->link($linkedHere)
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Este viticultor ya está vinculado a tu bodega.']);

        $this->assertSame(0, LinkRequest::count());
    }

    public function test_a_duplicate_request_returns_422_with_the_functional_message(): void
    {
        $viticulturist = $this->realViticulturist();
        $this->link($viticulturist)->assertStatus(202);

        $this->link($viticulturist)
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Ya existe una solicitud pendiente o rechazada recientemente.']);

        $this->assertSame(1, LinkRequest::count());
    }

    public function test_a_viticulturist_of_another_winery_is_refused_but_a_row_without_winery_does_not_block(): void
    {
        $ofAnotherWinery = $this->realViticulturist();
        $this->linkRow(User::factory()->winery()->create(['can_login' => true]), $ofAnotherWinery);
        $withRowWithoutWinery = $this->realViticulturist();
        $rowWithoutWinery = WineryViticulturist::create([
            'winery_id' => null,
            'viticulturist_id' => $withRowWithoutWinery->id,
            'source' => WineryViticulturist::SOURCE_VITICULTURIST,
            'parent_viticulturist_id' => $this->realViticulturist()->id,
        ]);

        $this->link($ofAnotherWinery)
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Este viticultor ya está vinculado a otra bodega.']);
        $this->link($withRowWithoutWinery)->assertStatus(202);

        $this->assertSame([$withRowWithoutWinery->id], LinkRequest::pluck('target_id')->all());
        $this->assertDatabaseCount('winery_viticulturist', 2);
        $this->assertNull($rowWithoutWinery->fresh()->winery_id);
    }

    public function test_an_unexpected_failure_is_not_turned_into_a_functional_422(): void
    {
        $viticulturist = $this->realViticulturist();
        $failure = new QueryException('mariadb', 'insert into `link_requests` (`type`) values (?)', ['winery_viticulturist_own'],
            new PDOException('SQLSTATE[HY000] [2002] Connection refused'));
        $this->mock(LinkRequestService::class, fn (MockInterface $mock) => $mock->shouldReceive('request')->once()->andThrow($failure));
        $this->withoutExceptionHandling();

        try {
            $this->link($viticulturist);
            $this->fail('Un fallo técnico no debe convertirse en una respuesta funcional.');
        } catch (QueryException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertDatabaseCount('winery_viticulturist', 0);
        $this->assertSame(0, NotebookAccessRequest::count());
    }

    private function api(User $user): self
    {
        Sanctum::actingAs($user, ['*']);

        return $this;
    }

    private function realViticulturist(array $attributes = []): User
    {
        return User::factory()->viticulturist()->create(array_merge(['name' => 'Rosa Vid', 'can_login' => true], $attributes));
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

    private function link(User $viticulturist): TestResponse
    {
        return $this->api($this->winery)->postJson(self::URL, ['viticulturist_id' => $viticulturist->id]);
    }
}
