<?php

namespace Tests\Feature\Api\Viticulturist;

use App\Livewire\Viticulturist\CampaignSign\Index as CampaignSignIndex;
use App\Models\Campaign;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * POST /api/v1/viticulturist/campaigns/{id}/lock (cierre operativo desde el móvil), conforme al contrato decidido el
 * 23/11/2026 (SEG-CAMPAÑAS-3c-SEC):
 *
 *  - `locked_at` es la fecha del primer cierre confirmado: otro cierre responde 422 y nunca la reescribe.
 *  - Cierra y desactiva, pero no firma: las firmas pendientes se completan después desde la pantalla de firma.
 *  - Contrato vigente que no cambia: el cierre exige rol de campo y propiedad, pero no un plan de pago.
 */
class CampaignLockTest extends ProducerTestCase
{
    private const DATA_KEYS = [
        'id', 'name', 'year', 'active', 'start_date', 'end_date', 'locked', 'locked_at',
        'mid_validation_signed', 'final_validation_signed', 'created_at',
    ];

    public function test_it_closes_and_deactivates_an_open_campaign_with_the_same_response_shape(): void
    {
        $owner = $this->makeProducer();
        $campaign = $this->campaign($owner, 'open');
        $before = $this->rowOf($campaign);
        $this->travel(3)->hours();

        $response = $this->lock($owner, $campaign)->assertOk();

        $this->assertSame(self::DATA_KEYS, array_keys($response->json('data')));
        $this->assertTrue($response->json('data.locked'));
        $this->assertFalse($response->json('data.active'));
        $this->assertSame([], array_values(array_diff(array_keys(array_diff_assoc($this->rowOf($campaign), $before)), ['locked_at', 'active', 'updated_at'])));
        $this->assertNotNull($this->rowOf($campaign)['locked_at']);
    }

    public function test_it_does_not_sign_anything_when_it_closes(): void
    {
        $owner = $this->makeProducer();
        $campaign = $this->campaign($owner, 'mid');
        $before = $this->rowOf($campaign);

        $this->lock($owner, $campaign)->assertOk();

        $after = $this->rowOf($campaign);
        foreach (['mid_validation_signed', 'mid_validation_date', 'mid_validation_user_id', 'final_validation_signed', 'final_validation_date', 'final_validation_user_id'] as $column) {
            $this->assertSame($before[$column], $after[$column], $column);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function lockedStates(): array
    {
        return ['cerrada por API' => ['api-locked'], 'cerrada por la firma final' => ['closed']];
    }

    #[DataProvider('lockedStates')]
    public function test_a_second_close_answers_422_and_leaves_the_row_untouched(string $state): void
    {
        $owner = $this->makeProducer();
        $campaign = $this->campaign($owner, $state);
        $before = $this->rowOf($campaign);
        $this->travel(3)->hours();

        $response = $this->lock($owner, $campaign)->assertStatus(422);

        $this->assertSame(['message' => 'La campaña ya está cerrada.'], $response->json());
        $this->assertSame($before, $this->rowOf($campaign));
    }

    public function test_two_consecutive_closes_keep_the_time_of_the_first_one(): void
    {
        $owner = $this->makeProducer();
        $campaign = $this->campaign($owner, 'open');

        $this->lock($owner, $campaign)->assertOk();
        $first = $this->rowOf($campaign);
        $this->travel(3)->hours();
        $this->lock($owner, $campaign)->assertStatus(422);

        $this->assertSame($first, $this->rowOf($campaign));
    }

    public function test_a_close_after_the_final_signature_keeps_the_lock_time_of_the_signature(): void
    {
        $owner = $this->makeProducer();
        $campaign = $this->campaign($owner, 'mid');
        Livewire::actingAs($owner)->withQueryParams(['selectedCampaignId' => $campaign->id])->test(CampaignSignIndex::class)
            ->set('confirmFinal', true)->call('signFinalValidation')->assertDispatched('toast', type: 'success');
        $signed = $this->rowOf($campaign);
        $this->travel(3)->hours();
        $this->app['auth']->forgetGuards();

        $this->lock($owner, $campaign)->assertStatus(422);

        $this->assertSame($signed, $this->rowOf($campaign));
    }

    public function test_it_requires_authentication_the_field_role_and_ownership_and_persists_nothing_otherwise(): void
    {
        $campaign = $this->campaign($this->makeProducer(), 'open');
        $before = $this->rowOf($campaign);

        $this->postJson("/api/v1/viticulturist/campaigns/{$campaign->id}/lock")->assertUnauthorized();
        $this->lock($this->makeWinery(), $campaign)->assertForbidden();
        $this->lock($this->makeOtherProducer(), $campaign)->assertNotFound();

        $this->assertSame($before, $this->rowOf($campaign));
    }

    #[DataProvider('freeRoles')]
    public function test_the_close_stays_available_without_a_paid_plan(string $role): void
    {
        $owner = User::factory()->create(['role' => $role, 'email_verified_at' => now(), 'is_beta_user' => false, 'beta_ends_at' => null]);
        $campaign = $this->campaign($owner, 'open');

        $this->lock($owner, $campaign)->assertOk();

        $this->assertNotNull($this->rowOf($campaign)['locked_at']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function freeRoles(): array
    {
        return ['viticultor' => ['viticulturist'], 'productor' => ['producer']];
    }

    public function test_the_close_reads_the_row_with_a_lock_inside_one_transaction_and_writes_once(): void
    {
        $owner = $this->makeProducer();
        $campaign = $this->campaign($owner, 'open');
        $other = $this->campaign($owner, 'open', 2021, false);
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = ['sql' => strtolower($query->sql), 'level' => DB::transactionLevel()];
        });
        $baseline = DB::transactionLevel();

        $this->lock($owner, $campaign)->assertOk();

        $writes = array_keys(array_filter($statements, fn (array $s) => preg_match('/^(insert|update|delete)\b/', $s['sql'])));
        $locks = array_keys(array_filter($statements, fn (array $s) => str_starts_with($s['sql'], 'select') && str_contains($s['sql'], 'from `campaigns`') && str_ends_with($s['sql'], 'for update')));
        $this->assertCount(1, $writes);
        $this->assertStringStartsWith('update `campaigns`', $statements[$writes[0]]['sql']);
        $this->assertNotEmpty($locks, 'La campaña se lee con FOR UPDATE.');
        $this->assertLessThan($writes[0], $locks[0]);
        $this->assertGreaterThan($baseline, $statements[$locks[0]]['level']);
        $this->assertGreaterThan($baseline, $statements[$writes[0]]['level']);
        $this->assertNull($this->rowOf($other)['locked_at']);
    }

    // ── Utilidades ───────────────────────────────────────────────────────────

    private function lock(User $user, Campaign $campaign): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($user, ['*']);

        return $this->postJson("/api/v1/viticulturist/campaigns/{$campaign->id}/lock");
    }

    /**
     * Estados: open, mid (intermedia firmada), api-locked (solo `locked_at`) y closed (cerrada por la firma final).
     */
    private function campaign(User $owner, string $state, int $year = 2022, bool $active = true): Campaign
    {
        $mid = ['mid_validation_signed' => true, 'mid_validation_date' => now()->subDays(40), 'mid_validation_user_id' => $owner->id];
        $final = ['final_validation_signed' => true, 'final_validation_date' => now()->subDays(30), 'final_validation_user_id' => $owner->id];

        $attributes = match ($state) {
            'open' => [],
            'mid' => $mid,
            'api-locked' => ['locked_at' => now()->subDays(10), 'active' => false],
            'closed' => $mid + $final + ['locked_at' => now()->subDays(30)],
        };

        return Campaign::factory()->forViticulturist($owner)->create(
            $attributes + ['name' => "Campaña {$year}", 'year' => $year, 'active' => $active, 'locked_at' => null]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function rowOf(Campaign $campaign): array
    {
        return (array) DB::table('campaigns')->where('id', $campaign->id)->first();
    }
}
