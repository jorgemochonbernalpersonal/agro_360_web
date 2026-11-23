<?php

namespace Tests\Feature\Viticulturist\CampaignSign;

use App\Livewire\Viticulturist\CampaignSign\Index as CampaignSignIndex;
use App\Models\Campaign;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ProducerTestCase;

/**
 * Contrato de las firmas de campo (SEG-CAMPAÑAS-3c-SEC), decidido por el propietario el 23/11/2026:
 *
 *  - `locked_at` es la fecha del primer cierre confirmado y ninguna firma ni otro cierre la sobrescribe.
 *  - El cierre operativo (API) y las firmas pueden ocurrir en momentos distintos: una campaña cerrada por la API
 *    conserva sus firmas pendientes y es legítimo completarlas después.
 *  - Una firma existente no se repite ni se sobrescribe, y la final sigue exigiendo la intermedia.
 *  - Firmar no modifica ningún otro dato de la campaña y la acción vuelve a autorizar rol, plan y propietario.
 */
class CampaignSignContractTest extends ProducerTestCase
{
    private const MID = ['mid_validation_signed', 'mid_validation_date', 'mid_validation_user_id'];

    private const FINAL = ['final_validation_signed', 'final_validation_date', 'final_validation_user_id'];

    private const SIGN_COMPONENT = 'viticulturist.campaign-sign';

    /**
     * @return array<string, array{0: string}>
     */
    public static function owners(): array
    {
        return ['viticultor' => ['viticulturist'], 'productor' => ['producer']];
    }

    // ── Firmas sobre una campaña abierta ─────────────────────────────────────

    #[DataProvider('owners')]
    public function test_the_mid_signature_is_recorded_on_an_open_campaign_without_closing_it(string $role): void
    {
        $owner = $this->userOn($role, 'beta');
        $campaign = $this->campaign($owner, 'open');
        $before = $this->rowOf($campaign);
        $this->travel(3)->hours();

        $this->screen($owner, $campaign)->set('confirmMid', true)->call('signMidValidation')->assertDispatched('toast', type: 'success');

        $this->assertChangedOnly($campaign, $before, [...self::MID, 'updated_at'], self::MID);
        $fresh = $campaign->fresh();
        $this->assertSame($owner->id, $fresh->mid_validation_user_id);
        $this->assertNull($fresh->locked_at);
    }

    #[DataProvider('owners')]
    public function test_the_final_signature_is_recorded_and_sets_the_lock_when_there_was_none(string $role): void
    {
        $owner = $this->userOn($role, 'beta');
        $campaign = $this->campaign($owner, 'mid');
        $before = $this->rowOf($campaign);
        $this->travel(3)->hours();

        $this->screen($owner, $campaign)->set('confirmFinal', true)->call('signFinalValidation')->assertDispatched('toast', type: 'success');

        $this->assertChangedOnly($campaign, $before, [...self::FINAL, 'locked_at', 'updated_at'], [...self::FINAL, 'locked_at']);
        $this->assertSame($owner->id, $campaign->fresh()->final_validation_user_id);
        $this->assertTrue($campaign->fresh()->active, 'Firmar no cambia la semántica de active.');
    }

    public function test_the_final_signature_requires_the_mid_signature_and_changes_nothing(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $open = $this->campaign($owner, 'open');
        $locked = $this->campaign($owner, 'api-locked', 2021);
        $before = $this->tableState();

        $this->screen($owner, $open)->set('confirmFinal', true)->call('signFinalValidation')->assertDispatched('toast', type: 'error');
        $this->screen($owner, $locked)->set('confirmFinal', true)->call('signFinalValidation')->assertDispatched('toast', type: 'error');

        $this->assertSame($before, $this->tableState());
    }

    public function test_both_signatures_require_the_confirmation_and_change_nothing_without_it(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $open = $this->campaign($owner, 'open');
        $mid = $this->campaign($owner, 'mid', 2021);
        $before = $this->tableState();

        $this->screen($owner, $open)->call('signMidValidation')->assertHasErrors('confirmMid');
        $this->screen($owner, $mid)->call('signFinalValidation')->assertHasErrors('confirmFinal');

        $this->assertSame($before, $this->tableState());
    }

    // ── Firmas pendientes tras un cierre por API ─────────────────────────────

    public function test_the_pending_mid_signature_is_completed_after_an_api_lock_and_keeps_the_lock(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'api-locked');
        $before = $this->rowOf($campaign);
        $this->travel(3)->hours();

        $this->screen($owner, $campaign)->set('confirmMid', true)->call('signMidValidation')->assertDispatched('toast', type: 'success');

        $this->assertChangedOnly($campaign, $before, [...self::MID, 'updated_at'], self::MID);
        $this->assertSame($before['locked_at'], $this->rowOf($campaign)['locked_at']);
    }

    public function test_the_pending_final_signature_is_completed_after_an_api_lock_and_keeps_the_lock(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'api-locked-mid');
        $before = $this->rowOf($campaign);
        $this->travel(3)->hours();

        $this->screen($owner, $campaign)->set('confirmFinal', true)->call('signFinalValidation')->assertDispatched('toast', type: 'success');

        $this->assertChangedOnly($campaign, $before, [...self::FINAL, 'updated_at'], self::FINAL);
        $row = $this->rowOf($campaign);
        $this->assertSame($before['locked_at'], $row['locked_at']);
        $this->assertGreaterThan($row['locked_at'], $row['final_validation_date'], 'La firma es posterior al cierre.');
    }

    public function test_both_pending_signatures_are_completed_in_order_and_never_move_the_lock(): void
    {
        $owner = $this->userOn('viticulturist', 'beta');
        $campaign = $this->campaign($owner, 'api-locked');
        $before = $this->rowOf($campaign);
        $screen = $this->screen($owner, $campaign);

        $this->travel(1)->hours();
        $screen->set('confirmMid', true)->call('signMidValidation')->assertDispatched('toast', type: 'success');
        $this->travel(1)->hours();
        $screen->set('confirmFinal', true)->call('signFinalValidation')->assertDispatched('toast', type: 'success');

        $this->assertChangedOnly($campaign, $before, [...self::MID, ...self::FINAL, 'updated_at'], [...self::MID, ...self::FINAL]);
        $this->assertSame($before['locked_at'], $this->rowOf($campaign)['locked_at']);
        $this->assertFalse($campaign->fresh()->active);
    }

    public function test_a_screen_opened_before_the_api_lock_signs_afterwards_and_keeps_the_api_lock(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'mid');
        $screen = $this->screen($owner, $campaign);

        $this->travel(1)->hours();
        $this->lockCampaign($campaign, now()->toDateTimeString());
        $locked = $this->rowOf($campaign)['locked_at'];
        $this->travel(1)->hours();

        $screen->set('confirmFinal', true)->call('signFinalValidation')->assertDispatched('toast', type: 'success');

        $this->assertTrue($campaign->fresh()->final_validation_signed);
        $this->assertSame($locked, $this->rowOf($campaign)['locked_at']);
    }

    public function test_a_snapshot_taken_before_the_api_lock_signs_afterwards_and_keeps_the_api_lock(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'mid');
        $snapshot = $this->snapshotOf($owner, $this->screenUrl($owner, $campaign));

        $this->travel(1)->hours();
        $this->lockCampaign($campaign, now()->toDateTimeString());
        $locked = $this->rowOf($campaign)['locked_at'];
        $this->travel(1)->hours();

        $this->postToLivewire($owner, $snapshot, ['signFinalValidation'], ['confirmFinal' => true])->assertOk();

        $this->assertTrue($campaign->fresh()->final_validation_signed);
        $this->assertSame($locked, $this->rowOf($campaign)['locked_at']);
    }

    // ── Firmas repetidas ─────────────────────────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function repeatedSignatures(): array
    {
        return [
            'intermedia ya firmada' => ['mid', 'mid'],
            'intermedia sobre cerrada por la web' => ['closed', 'mid'],
            'final sobre cerrada por la web' => ['closed', 'final'],
            'intermedia sobre cerrada por API con intermedia' => ['api-locked-mid', 'mid'],
        ];
    }

    #[DataProvider('repeatedSignatures')]
    public function test_a_repeated_signature_is_refused_and_leaves_the_row_untouched(string $state, string $operation): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, $state);
        $before = $this->rowOf($campaign);
        $this->travel(3)->hours();

        $this->sign($owner, $campaign, $operation)->assertDispatched('toast', type: 'error');

        $this->assertSame($before, $this->rowOf($campaign));
    }

    public function test_signing_twice_in_the_same_screen_keeps_the_first_date_and_the_lock(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'mid');
        $screen = $this->screen($owner, $campaign);
        $screen->set('confirmFinal', true)->call('signFinalValidation')->assertDispatched('toast', type: 'success');
        $afterFirst = $this->rowOf($campaign);
        $this->travel(3)->hours();

        $screen->set('confirmFinal', true)->call('signFinalValidation')->assertDispatched('toast', type: 'error');

        $this->assertSame($afterFirst, $this->rowOf($campaign));
    }

    // ── Autorización repetida en cada acción ─────────────────────────────────

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function plans(): array
    {
        $matrix = [];
        foreach (['producer', 'viticulturist'] as $role) {
            foreach (['beta' => true, 'subscribed' => true, 'expired' => false, 'free' => false] as $plan => $allowed) {
                $matrix["{$role} {$plan}"] = [$role, $plan, $allowed];
            }
        }

        return $matrix;
    }

    #[DataProvider('plans')]
    public function test_each_signature_action_requires_the_financial_stats_capability(string $role, string $plan, bool $allowed): void
    {
        $owner = $this->userOn($role, $plan);
        $open = $this->campaign($owner, 'open');
        $mid = $this->campaign($owner, 'mid', 2021);
        $before = $this->tableState();

        $this->sign($owner, $open, 'mid')->assertDispatched('toast', type: $allowed ? 'success' : 'error');
        $this->sign($owner, $mid, 'final')->assertDispatched('toast', type: $allowed ? 'success' : 'error');

        if (! $allowed) {
            $this->assertSame($before, $this->tableState());
        } else {
            $this->assertTrue($open->fresh()->mid_validation_signed);
            $this->assertTrue($mid->fresh()->final_validation_signed);
        }
    }

    public function test_a_user_who_lost_the_plan_cannot_replay_the_screen_of_a_paid_user(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $expired = $this->userOn('producer', 'expired');
        $campaign = $this->campaign($owner, 'open');
        $ownMid = $this->campaign($expired, 'mid', 2021);
        $ownOpen = $this->campaign($expired, 'open', 2020, false);
        $snapshot = $this->snapshotOf($owner, $this->screenUrl($owner, $campaign));
        $before = $this->tableState();

        $this->postChain($expired, $snapshot, [[[], ['selectedCampaignId' => $ownMid->id]], [['signFinalValidation'], ['confirmFinal' => true]]])->assertOk();
        $this->postChain($expired, $snapshot, [[[], ['selectedCampaignId' => $ownOpen->id]], [['signMidValidation'], ['confirmMid' => true]]])->assertOk();

        $this->assertSame($before, $this->tableState());
    }

    public function test_a_role_without_field_access_cannot_sign_even_with_an_active_plan(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $winery = $this->userOn('winery', 'beta');
        $campaign = $this->campaign($owner, 'open');
        $own = $this->campaign($winery, 'open', 2021);
        $snapshot = $this->snapshotOf($owner, $this->screenUrl($owner, $campaign));
        $before = $this->tableState();

        $this->postToLivewire($winery, $snapshot, ['signMidValidation'], ['confirmMid' => true])->assertForbidden();
        $this->postChain($winery, $snapshot, [[[], ['selectedCampaignId' => $own->id]], [['signMidValidation'], ['confirmMid' => true]]])->assertForbidden();

        $this->assertSame($before, $this->tableState());
    }

    #[DataProvider('signatureActions')]
    public function test_another_owner_cannot_sign_with_the_snapshot_of_the_owner_screen(string $state, string $action, string $flag): void
    {
        $owner = $this->userOn('producer', 'beta');
        $intruder = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, $state);
        $this->campaign($intruder, 'open', 2020);
        $snapshot = $this->snapshotOf($owner, $this->screenUrl($owner, $campaign));
        $before = $this->tableState();

        $this->postToLivewire($intruder, $snapshot, [$action], [$flag => true])->assertOk();
        $this->postChain($intruder, $snapshot, [[[], ['selectedCampaignId' => $campaign->id]], [[$action], [$flag => true]]])->assertOk();

        $this->assertSame($before, $this->tableState());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function signatureActions(): array
    {
        return [
            'intermedia' => ['open', 'signMidValidation', 'confirmMid'],
            'final' => ['mid', 'signFinalValidation', 'confirmFinal'],
        ];
    }

    // ── Lectura obsoleta: otro proceso confirma entre la lectura y la escritura ─

    public function test_a_lock_committed_after_the_first_read_is_not_overwritten_by_the_final_signature(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'mid');
        $screen = $this->screen($owner, $campaign)->set('confirmFinal', true);
        $this->travel(1)->hours();
        $lock = now()->toDateTimeString();
        $this->competitorCommitsAfterFirstRead($campaign, ['locked_at' => $lock, 'active' => false]);
        $this->travel(1)->hours();

        $screen->call('signFinalValidation')->assertDispatched('toast', type: 'success');

        $row = $this->rowOf($campaign);
        $this->assertSame($lock, $row['locked_at']);
        $this->assertSame(1, (int) $row['final_validation_signed']);
        $this->assertSame(0, (int) $row['active']);
    }

    public function test_a_lock_committed_after_the_first_read_is_not_overwritten_by_the_mid_signature(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'open');
        $screen = $this->screen($owner, $campaign)->set('confirmMid', true);
        $lock = now()->toDateTimeString();
        $this->competitorCommitsAfterFirstRead($campaign, ['locked_at' => $lock, 'active' => false]);
        $this->travel(2)->hours();

        $screen->call('signMidValidation')->assertDispatched('toast', type: 'success');

        $row = $this->rowOf($campaign);
        $this->assertSame($lock, $row['locked_at']);
        $this->assertSame(1, (int) $row['mid_validation_signed']);
    }

    public function test_a_final_signature_committed_after_the_first_read_is_not_overwritten(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'mid');
        $screen = $this->screen($owner, $campaign)->set('confirmFinal', true);
        $this->travel(1)->hours();
        $signedAt = now()->toDateTimeString();
        $this->competitorCommitsAfterFirstRead($campaign, [
            'final_validation_signed' => true, 'final_validation_date' => $signedAt,
            'final_validation_user_id' => $owner->id, 'locked_at' => $signedAt,
        ]);
        $this->travel(2)->hours();

        $screen->call('signFinalValidation')->assertDispatched('toast', type: 'error');

        $row = $this->rowOf($campaign);
        $this->assertSame($signedAt, $row['final_validation_date']);
        $this->assertSame($signedAt, $row['locked_at']);
    }

    public function test_a_mid_signature_committed_after_the_first_read_is_not_overwritten(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'open');
        $screen = $this->screen($owner, $campaign)->set('confirmMid', true);
        $this->travel(1)->hours();
        $signedAt = now()->toDateTimeString();
        $this->competitorCommitsAfterFirstRead($campaign, [
            'mid_validation_signed' => true, 'mid_validation_date' => $signedAt, 'mid_validation_user_id' => $owner->id,
        ]);
        $this->travel(2)->hours();

        $screen->call('signMidValidation')->assertDispatched('toast', type: 'error');

        $this->assertSame($signedAt, $this->rowOf($campaign)['mid_validation_date']);
    }

    // ── Atomicidad: una transacción, una fila bloqueada, una escritura ───────

    public function test_each_signature_runs_in_one_transaction_that_locks_the_row_before_the_single_write(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'open');
        $other = $this->campaign($owner, 'open', 2021, false);
        $screen = $this->screen($owner, $campaign);

        $mid = $this->observe(fn () => $screen->set('confirmMid', true)->call('signMidValidation'));
        $final = $this->observe(fn () => $screen->set('confirmFinal', true)->call('signFinalValidation'));

        foreach ([$mid, $final] as $statements) {
            $this->assertLockedSingleWrite($statements);
        }
        $this->assertFalse($other->fresh()->mid_validation_signed);
    }

    public function test_the_final_signature_does_not_even_write_locked_at_when_the_campaign_is_already_locked(): void
    {
        $owner = $this->userOn('producer', 'beta');
        $campaign = $this->campaign($owner, 'api-locked-mid');
        $screen = $this->screen($owner, $campaign)->set('confirmFinal', true);

        $statements = $this->observe(fn () => $screen->call('signFinalValidation'));

        $writes = array_values(array_filter($statements, fn (array $s) => preg_match('/^(insert|update|delete)\b/', $s['sql'])));
        $this->assertCount(1, $writes);
        $this->assertStringNotContainsString('`locked_at`', $writes[0]['sql']);
    }

    // ── Utilidades ───────────────────────────────────────────────────────────

    private function sign(User $owner, Campaign $campaign, string $operation): \Livewire\Features\SupportTesting\Testable
    {
        $screen = $this->screen($owner, $campaign);

        return $operation === 'mid'
            ? $screen->set('confirmMid', true)->call('signMidValidation')
            : $screen->set('confirmFinal', true)->call('signFinalValidation');
    }

    private function userOn(string $role, string $plan): User
    {
        $attributes = ['role' => $role, 'email_verified_at' => now(), 'is_beta_user' => false, 'beta_ends_at' => null];

        $attributes = match ($plan) {
            'beta' => ['is_beta_user' => true, 'beta_ends_at' => now()->addYear()] + $attributes,
            'expired' => ['is_beta_user' => true, 'beta_ends_at' => now()->subDay()] + $attributes,
            default => $attributes,
        };

        $user = User::factory()->create($attributes);

        if ($plan === 'subscribed') {
            Subscription::factory()->active()->create(['user_id' => $user->id]);
        }

        return $user;
    }

    /**
     * Estados: open, mid (intermedia firmada), closed (cerrada por la firma final), api-locked (solo `locked_at`, como
     * deja el cierre por API: inactiva y sin firmas) y api-locked-mid (cerrada por API con la intermedia firmada).
     */
    private function campaign(User $owner, string $state, int $year = 2022, ?bool $active = null): Campaign
    {
        $mid = ['mid_validation_signed' => true, 'mid_validation_date' => now()->subDays(40), 'mid_validation_user_id' => $owner->id];
        $final = ['final_validation_signed' => true, 'final_validation_date' => now()->subDays(30), 'final_validation_user_id' => $owner->id];

        $attributes = match ($state) {
            'open' => [],
            'mid' => $mid,
            'closed' => $mid + $final + ['locked_at' => now()->subDays(30)],
            'api-locked' => ['locked_at' => now()->subDays(10)],
            'api-locked-mid' => $mid + ['locked_at' => now()->subDays(10)],
        };

        return Campaign::factory()->forViticulturist($owner)->create($attributes + [
            'name' => "Campaña {$year}", 'year' => $year, 'locked_at' => null,
            'active' => $active ?? ! str_starts_with($state, 'api-locked'),
        ]);
    }

    private function screen(User $owner, Campaign $campaign): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::actingAs($owner)->withQueryParams(['selectedCampaignId' => $campaign->id])->test(CampaignSignIndex::class);
    }

    private function screenUrl(User $owner, Campaign $campaign): string
    {
        $prefix = $owner->isProducer() ? 'producer' : 'viticulturist';

        return route("{$prefix}.campaign-sign.index", ['selectedCampaignId' => $campaign->id]);
    }

    /**
     * Emula el cierre por API de otro proceso, confirmado directamente en la base de datos.
     */
    private function lockCampaign(Campaign $campaign, string $at): void
    {
        DB::table('campaigns')->where('id', $campaign->id)->update(['locked_at' => $at, 'active' => false]);
    }

    /**
     * Un competidor confirma `$columns` justo después de la primera lectura de la campaña en la petición. El código que
     * no vuelva a leer la fila bajo bloqueo trabaja con un estado obsoleto y lo pisa.
     *
     * @param array<string, mixed> $columns
     */
    private function competitorCommitsAfterFirstRead(Campaign $campaign, array $columns): void
    {
        $fired = false;
        Event::listen('eloquent.retrieved: '.Campaign::class, function (Campaign $model) use (&$fired, $campaign, $columns) {
            if ($fired || $model->id !== $campaign->id) {
                return;
            }
            $fired = true;
            DB::table('campaigns')->where('id', $campaign->id)->update($columns);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function rowOf(Campaign $campaign): array
    {
        return (array) DB::table('campaigns')->where('id', $campaign->id)->first();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tableState(): array
    {
        return DB::table('campaigns')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /**
     * Comprueba que la fila solo cambió en las columnas permitidas y que cambiaron todas las exigidas.
     *
     * @param array<string, mixed> $before
     * @param array<int, string>   $allowed
     * @param array<int, string>   $required
     */
    private function assertChangedOnly(Campaign $campaign, array $before, array $allowed, array $required): void
    {
        $changed = array_keys(array_diff_assoc($this->rowOf($campaign), $before));

        $this->assertSame([], array_values(array_diff($changed, $allowed)), 'Columnas modificadas fuera de lo permitido.');
        $this->assertSame([], array_values(array_diff($required, $changed)), 'Columnas que debían cambiar y no cambiaron.');
    }

    /**
     * @param array<int, array{sql: string, level: int, baseline: int}> $statements
     */
    private function assertLockedSingleWrite(array $statements): void
    {
        $writes = array_keys(array_filter($statements, fn (array $s) => preg_match('/^(insert|update|delete)\b/', $s['sql'])));
        $locks = array_keys(array_filter($statements, fn (array $s) => str_starts_with($s['sql'], 'select') && str_contains($s['sql'], 'from `campaigns`') && str_ends_with($s['sql'], 'for update')));

        $this->assertCount(1, $writes, 'Una sola escritura.');
        $this->assertStringStartsWith('update `campaigns`', $statements[$writes[0]]['sql']);
        $this->assertNotEmpty($locks, 'La fila se lee con FOR UPDATE.');
        $this->assertLessThan($writes[0], $locks[0], 'El bloqueo precede a la escritura.');
        $this->assertGreaterThan($statements[$writes[0]]['baseline'], $statements[$locks[0]]['level'], 'La lectura bloqueada va dentro de una transacción.');
        $this->assertGreaterThan($statements[$writes[0]]['baseline'], $statements[$writes[0]]['level'], 'La escritura va dentro de la misma transacción.');
    }

    /**
     * @return array<int, array{sql: string, level: int, baseline: int}>
     */
    private function observe(callable $action): array
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = ['sql' => strtolower($query->sql), 'level' => DB::transactionLevel()];
        });
        $baseline = DB::transactionLevel();
        $action();

        return array_map(fn (array $statement) => $statement + ['baseline' => $baseline], $statements);
    }

    private function snapshotOf(User $user, string $pageUrl): string
    {
        $page = $this->actingAs($user)->get($pageUrl)->assertOk();

        preg_match_all('/wire:snapshot="([^"]*)"/', $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $raw) => html_entity_decode($raw, ENT_QUOTES))
            ->first(fn (string $json) => json_decode($json, true)['memo']['name'] === self::SIGN_COMPONENT);
        $this->assertNotNull($snapshot, "La página {$pageUrl} no trae el componente ".self::SIGN_COMPONENT.'.');

        return $snapshot;
    }

    /**
     * Un usuario reutiliza un snapshot ajeno en varias peticiones, encadenando el snapshot que devuelve cada respuesta
     * (Livewire aplica el cambio de campaña después del resto de actualizaciones de la misma petición).
     *
     * @param array<int, array{0: array<int, string>, 1: array<string, mixed>}> $steps métodos y actualizaciones de cada petición
     */
    private function postChain(User $user, string $snapshot, array $steps): TestResponse
    {
        foreach ($steps as $index => [$methods, $updates]) {
            $response = $this->postToLivewire($user, $snapshot, $methods, $updates);

            if ($index < count($steps) - 1) {
                $snapshot = $response->assertOk()->json('components.0.snapshot');
            }
        }

        return $response;
    }

    /**
     * Envía el snapshot al endpoint real de Livewire con la sesión indicada. Está firmado, pero no pertenece a nadie.
     *
     * @param array<int, string>   $methods
     * @param array<string, mixed> $updates
     */
    private function postToLivewire(User $user, string $snapshot, array $methods, array $updates = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->withHeaders(['X-Livewire' => 'true'])->postJson(
            '/'.ltrim(app(HandleRequests::class)->getUpdateUri(), '/'),
            ['components' => [[
                'snapshot' => $snapshot,
                'updates' => $updates,
                'calls' => array_map(fn (string $method) => ['path' => '', 'method' => $method, 'params' => []], $methods),
            ]]]
        );
    }
}
