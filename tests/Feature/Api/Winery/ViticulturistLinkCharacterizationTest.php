<?php

namespace Tests\Feature\Api\Winery;

use App\Models\NotebookAccessRequest;
use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Caracterización de `POST /api/v1/winery/viticulturists/link` (vínculo C1 por API)
 * con el interruptor `links.enabled.winery_viticulturist_own` APAGADO.
 *
 * Fija lo que el código hace HOY. Lo marcado como «defecto heredado» NO es una
 * regla funcional aprobada: se documenta para detectar cambios accidentales.
 */
class ViticulturistLinkCharacterizationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/winery/viticulturists/link';

    private User $winery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->winery = User::factory()->winery()->create(['can_login' => true, 'is_beta_user' => true]);
    }

    // ── cuenta real sin vínculo previo ────────────────────────────────────────

    public function test_link_returns_201_with_the_current_response_schema(): void
    {
        $viticulturist = $this->realViticulturist(['email' => 'rosa@example.com']);

        $response = $this->link($viticulturist)->assertStatus(201);

        $this->assertSame(['message', 'data'], array_keys($response->json()));
        $this->assertSame('Rosa Vid ha sido vinculado a tu bodega.', $response->json('message'));
        $this->assertSame([
            'id' => $viticulturist->id,
            'name' => 'Rosa Vid',
            'email' => 'rosa@example.com',
            'can_login' => true,
            'source' => WineryViticulturist::SOURCE_OWN,
            'notes' => null,
            'notebook_access' => false,
            'has_pending_invitation' => false,
            'invitation_sent_at' => null,
            'invitation_expires_at' => null,
        ], $response->json('data'));
    }

    public function test_link_creates_the_row_with_current_column_values(): void
    {
        $viticulturist = $this->realViticulturist();

        $this->link($viticulturist)->assertStatus(201);

        $this->assertDatabaseCount('winery_viticulturist', 1);
        $row = WineryViticulturist::firstOrFail();
        $this->assertSame($this->winery->id, $row->winery_id);
        $this->assertSame($viticulturist->id, $row->viticulturist_id);
        $this->assertSame(WineryViticulturist::SOURCE_OWN, $row->source);
        $this->assertSame($this->winery->id, $row->assigned_by);
        $this->assertFalse($row->notebook_access);
        $this->assertNull($row->supervisor_id);
        $this->assertNull($row->parent_viticulturist_id);
        $this->assertNull($row->notes);
        $this->assertNull($row->link_request_id);
    }

    public function test_link_silently_creates_a_pending_notebook_access_request(): void
    {
        Notification::fake();
        $viticulturist = $this->realViticulturist();

        $this->link($viticulturist)->assertStatus(201);

        $this->assertSame(1, NotebookAccessRequest::count());
        $request = NotebookAccessRequest::firstOrFail();
        $this->assertSame($this->winery->id, $request->winery_id);
        $this->assertSame($viticulturist->id, $request->viticulturist_id);
        $this->assertNull($request->supervisor_id);
        $this->assertSame(NotebookAccessRequest::STATUS_PENDING, $request->status);
        $this->assertNotNull($request->requested_at);
        $this->assertNull($request->responded_at);
        // «Silenciosa»: no se avisa al viticultor.
        Notification::assertNothingSent();
    }

    public function test_link_flushes_the_notebook_badge_cache_through_the_model_hook(): void
    {
        $viticulturist = $this->realViticulturist();
        $key = "nav_badge_notebook_access_{$viticulturist->id}";
        Cache::put($key, 0, 600);

        $this->link($viticulturist)->assertStatus(201);

        $this->assertFalse(Cache::has($key));
    }

    public function test_link_does_not_inherit_beta_unlike_livewire(): void
    {
        $this->winery->update(['is_beta_user' => true, 'beta_ends_at' => now()->addDays(20)->endOfDay()]);
        $viticulturist = $this->realViticulturist(['is_beta_user' => false]);

        $this->link($viticulturist)->assertStatus(201);

        $this->assertFalse((bool) $viticulturist->fresh()->is_beta_user);
    }

    public function test_link_uses_no_link_infrastructure(): void
    {
        $this->link($this->realViticulturist())->assertStatus(201);

        $this->assertSame(0, DB::table('link_requests')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('event', 'like', 'link_%')->count());
        $this->assertFalse(config('links.enabled.winery_viticulturist_own'));
    }

    public function test_link_forgets_the_has_viticulturists_cache_through_the_created_observer(): void
    {
        $key = "winery:{$this->winery->id}:has_viticulturists";
        Cache::put($key, false, 600);

        $this->link($this->realViticulturist())->assertStatus(201);

        $this->assertFalse(Cache::has($key));
    }

    // ── solicitudes de cuaderno previas ───────────────────────────────────────

    public function test_link_does_not_duplicate_an_existing_pending_notebook_request(): void
    {
        $viticulturist = $this->realViticulturist();
        NotebookAccessRequest::create([
            'winery_id' => $this->winery->id,
            'viticulturist_id' => $viticulturist->id,
            'status' => NotebookAccessRequest::STATUS_PENDING,
            'requested_at' => now()->subDay(),
        ]);

        $this->link($viticulturist)->assertStatus(201);

        $this->assertSame(1, NotebookAccessRequest::count());
    }

    /**
     * DEFECTO HEREDADO (no regla aprobada): `notebook_access_requests` tiene una
     * clave única (winery_id, viticulturist_id) y el controlador solo comprueba
     * las solicitudes PENDIENTES. Con una solicitud previa ya respondida el INSERT
     * falla (500) y, como no hay transacción, la fila de vínculo ya está creada.
     */
    public function test_link_after_an_answered_notebook_request_fails_with_500_but_keeps_the_link_row_inherited_defect(): void
    {
        $viticulturist = $this->realViticulturist();
        NotebookAccessRequest::create([
            'winery_id' => $this->winery->id,
            'viticulturist_id' => $viticulturist->id,
            'status' => NotebookAccessRequest::STATUS_REJECTED,
            'requested_at' => now()->subDays(5),
            'responded_at' => now()->subDays(4),
        ]);

        $this->link($viticulturist)->assertStatus(500);

        $this->assertSame(1, WineryViticulturist::where('winery_id', $this->winery->id)
            ->where('viticulturist_id', $viticulturist->id)->count());
        $this->assertSame(1, NotebookAccessRequest::count());
        $this->assertSame(0, NotebookAccessRequest::pending()->count());
        $this->link($viticulturist)->assertStatus(422);
    }

    // ── fila sin bodega (winery_id NULL) ──────────────────────────────────────

    public function test_link_updates_the_row_without_winery_and_keeps_its_other_columns(): void
    {
        $viticulturist = $this->realViticulturist();
        $parent = $this->realViticulturist();
        $existing = $this->rowWithoutWinery($viticulturist, $parent);

        $response = $this->link($viticulturist)->assertStatus(201);

        $this->assertDatabaseCount('winery_viticulturist', 1);
        $row = $existing->fresh();
        $this->assertSame($this->winery->id, $row->winery_id);
        $this->assertSame(WineryViticulturist::SOURCE_OWN, $row->source);
        $this->assertSame($this->winery->id, $row->assigned_by);
        // Efecto actual de usar `update`: lo que ya traía la fila se conserva.
        $this->assertSame($parent->id, $row->parent_viticulturist_id);
        $this->assertTrue($row->notebook_access);
        $this->assertSame('Nota previa', $row->notes);
        $this->assertNull($row->link_request_id);
        $this->assertTrue($response->json('data.notebook_access'));
        $this->assertSame('Nota previa', $response->json('data.notes'));
    }

    public function test_link_through_the_row_without_winery_also_creates_the_notebook_request_and_skips_the_observer(): void
    {
        $viticulturist = $this->realViticulturist();
        $this->rowWithoutWinery($viticulturist, $this->realViticulturist());
        $key = "winery:{$this->winery->id}:has_viticulturists";
        Cache::put($key, false, 600);

        $this->link($viticulturist)->assertStatus(201);

        $this->assertSame(1, NotebookAccessRequest::pending()->where('viticulturist_id', $viticulturist->id)->count());
        // Peculiaridad actual: `update` no dispara `created`, la caché queda sin vaciar.
        $this->assertTrue(Cache::has($key));
    }

    // ── bloqueos y validación ─────────────────────────────────────────────────

    public function test_link_when_already_linked_to_this_winery_returns_422_and_writes_nothing(): void
    {
        $viticulturist = $this->realViticulturist();
        $row = $this->linkRow($this->winery, $viticulturist);
        $before = $row->fresh()->toArray();

        $this->link($viticulturist)
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Este viticultor ya está vinculado a tu bodega.']);

        $this->assertDatabaseCount('winery_viticulturist', 1);
        $this->assertSame($before, $row->fresh()->toArray());
        $this->assertSame(0, NotebookAccessRequest::count());
    }

    /**
     * DEFECTO HEREDADO (no regla aprobada): la API no comprueba que el viticultor
     * ya pertenezca a otra bodega, a diferencia de Livewire, que lo bloquea.
     */
    public function test_link_allows_linking_an_account_that_already_belongs_to_another_winery_inherited_defect(): void
    {
        $otherWinery = User::factory()->winery()->create(['can_login' => true, 'is_beta_user' => true]);
        $viticulturist = $this->realViticulturist();
        $this->linkRow($otherWinery, $viticulturist);

        $this->link($viticulturist)->assertStatus(201);

        $this->assertSame(2, WineryViticulturist::where('viticulturist_id', $viticulturist->id)->count());
        $this->assertSame(1, WineryViticulturist::where('winery_id', $this->winery->id)->count());
        $this->assertSame(1, WineryViticulturist::where('winery_id', $otherWinery->id)->count());
        $this->assertSame(
            1,
            NotebookAccessRequest::pending()->where('winery_id', $this->winery->id)->count(),
        );
    }

    public function test_link_validates_the_viticulturist_id_field(): void
    {
        $api = $this->api($this->winery);

        $api->postJson(self::URL, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['viticulturist_id']);
        $api->postJson(self::URL, ['viticulturist_id' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['viticulturist_id']);
        $api->postJson(self::URL, ['viticulturist_id' => 999999])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['viticulturist_id']);

        $this->assertDatabaseCount('winery_viticulturist', 0);
    }

    // ── cuentas fantasma y objetivos no válidos ───────────────────────────────

    public function test_link_with_ghost_or_non_viticulturist_targets_returns_404_and_writes_nothing(): void
    {
        $ghost = User::factory()->viticulturist()->create(['can_login' => false]);
        $targets = [
            $ghost,
            User::factory()->winery()->create(['can_login' => true]),
            User::factory()->producer()->create(['can_login' => true]),
        ];

        foreach ($targets as $target) {
            $this->link($target)->assertStatus(404);
        }

        $this->assertDatabaseCount('winery_viticulturist', 0);
        $this->assertSame(0, NotebookAccessRequest::count());
    }

    public function test_link_with_a_ghost_already_linked_here_returns_404_not_the_already_linked_422(): void
    {
        $ghost = User::factory()->viticulturist()->create(['can_login' => false]);
        $this->linkRow($this->winery, $ghost);

        // A diferencia de Livewire, aquí findOrFail va antes que la comprobación de vínculo previo.
        $this->link($ghost)->assertStatus(404);

        $this->assertDatabaseCount('winery_viticulturist', 1);
    }

    // ── autenticación, rol y alcance de datos ─────────────────────────────────

    public function test_link_requires_authentication(): void
    {
        $this->postJson(self::URL, ['viticulturist_id' => $this->realViticulturist()->id])->assertStatus(401);
    }

    public function test_link_is_forbidden_for_a_viticulturist(): void
    {
        $caller = User::factory()->viticulturist()->create(['can_login' => true]);
        $target = $this->realViticulturist();

        $this->api($caller)->postJson(self::URL, ['viticulturist_id' => $target->id])->assertStatus(403);

        $this->assertDatabaseCount('winery_viticulturist', 0);
    }

    public function test_after_linking_the_new_row_is_listed_in_the_winery_index(): void
    {
        $viticulturist = $this->realViticulturist();
        $this->link($viticulturist)->assertStatus(201);

        $ids = collect($this->api($this->winery)->getJson('/api/v1/winery/viticulturists')->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($viticulturist->id));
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

    private function linkRow(User $winery, User $viticulturist): WineryViticulturist
    {
        return WineryViticulturist::create([
            'winery_id' => $winery->id,
            'viticulturist_id' => $viticulturist->id,
            'source' => WineryViticulturist::SOURCE_OWN,
            'assigned_by' => $winery->id,
        ]);
    }

    private function rowWithoutWinery(User $viticulturist, User $parent): WineryViticulturist
    {
        return WineryViticulturist::create([
            'winery_id' => null,
            'viticulturist_id' => $viticulturist->id,
            'source' => WineryViticulturist::SOURCE_VITICULTURIST,
            'assigned_by' => null,
            'parent_viticulturist_id' => $parent->id,
            'notebook_access' => true,
            'notes' => 'Nota previa',
        ]);
    }

    private function link(User $viticulturist): \Illuminate\Testing\TestResponse
    {
        return $this->api($this->winery)->postJson(self::URL, ['viticulturist_id' => $viticulturist->id]);
    }
}
