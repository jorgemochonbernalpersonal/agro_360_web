<?php

namespace Tests\Feature\Winery\Harvest;

use App\Exceptions\HarvestStockException;
use App\Livewire\Winery\Harvest\Reception\Assign;
use App\Livewire\Winery\Harvest\Reception\Edit;
use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\ContainerHistory;
use App\Models\Harvest;
use App\Models\HarvestStock;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Feature\WineryTestCase;
use Tests\Traits\CreatesDeliveryScenario;

/**
 * Winery reception consumers must reject an unprovable or impossible stock operation with a
 * controlled business error, leaving harvest, ledger, state, capacity and history untouched.
 */
class ReceptionStockIntegrityTest extends WineryTestCase
{
    use CreatesDeliveryScenario;

    private Container $origin;

    private Container $target;

    private Harvest $reception;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpScenario();
        $this->actingAs($this->winery);
        $this->origin = $this->makeContainer(['name' => 'Cuba origen']);
        $this->target = $this->makeContainer(['name' => 'Cuba destino']);
        $this->reception = $this->makeWineryReception(['container_id' => $this->origin->id]);
    }

    // ─── API ─────────────────────────────────────────────────────────────────

    public function test_api_weight_change_without_a_ledger_returns_422_and_leaves_no_trace(): void
    {
        $this->dropLedger();

        $this->assertApiRejects(['total_weight' => 1200], 'stock');
    }

    public function test_api_container_change_without_a_ledger_returns_422_and_leaves_no_trace(): void
    {
        $this->dropLedger();

        $this->assertApiRejects(['container_id' => $this->target->id], 'stock');
    }

    public function test_api_transfer_with_a_negative_state_returns_422_and_leaves_no_trace(): void
    {
        $this->corruptState(-50);

        $this->assertApiRejects(['container_id' => $this->target->id], 'stock');
    }

    public function test_api_weight_increase_beyond_capacity_returns_422_and_leaves_no_trace(): void
    {
        $this->origin->update(['capacity' => 1100]);

        $this->assertApiRejects(['total_weight' => 1200], 'container_id');
    }

    public function test_api_transfer_to_a_full_container_returns_422_and_leaves_no_trace(): void
    {
        $this->target->update(['capacity' => 500]);

        $this->assertApiRejects(['container_id' => $this->target->id], 'container_id');
    }

    public function test_api_rejection_never_exposes_container_names_ids_or_figures(): void
    {
        $foreign = $this->makeContainer([
            'user_id' => $this->makeOtherWinery()->id, 'name' => 'Cuba secreta ajena', 'capacity' => 77,
        ]);

        $own = $this->makeContainer(['name' => 'Cuba secreta propia', 'capacity' => 77]);

        $this->assertNoLeak($this->apiUpdate(['container_id' => $foreign->id])->assertNotFound()->getContent());
        $this->assertNoLeak($this->apiUpdate(['container_id' => $own->id])->assertStatus(422)->getContent());
    }

    public function test_api_create_beyond_capacity_returns_422_and_creates_nothing(): void
    {
        $this->target->update(['capacity' => 100]);
        $before = [Harvest::count(), HarvestStock::count(), ContainerHistory::count()];
        Sanctum::actingAs($this->winery, ['*']);

        $this->postJson('/api/v1/winery/grape-receptions', [
            'viticulturist_id' => $this->viticulturist->id,
            'total_weight' => 500,
            'harvest_start_date' => '2024-09-16',
            'vintage_year' => 2024,
            'plot_planting_id' => $this->planting->id,
            'container_id' => $this->target->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['container_id']);

        $this->assertSame($before, [Harvest::count(), HarvestStock::count(), ContainerHistory::count()]);
        $this->assertSame(0.0, $this->used($this->target));
    }

    public function test_api_valid_update_still_moves_the_stock(): void
    {
        $this->apiUpdate(['total_weight' => 1200, 'container_id' => $this->target->id])->assertOk();

        $this->assertSame([0.0, 1200.0], [$this->used($this->origin), $this->used($this->target)]);
    }

    // ─── Livewire ────────────────────────────────────────────────────────────

    public function test_assign_without_a_ledger_shows_a_field_error_and_leaves_no_trace(): void
    {
        $this->dropLedger();

        $this->assertAssignRejects('libro de stock');
    }

    public function test_assign_with_a_negative_state_shows_a_field_error_and_leaves_no_trace(): void
    {
        $this->corruptState(-50);

        $this->assertAssignRejects('existencia física negativa');
    }

    public function test_assign_still_works_with_a_legitimate_ledger(): void
    {
        $this->assign()->assertHasNoErrors();

        $this->assertSame([0.0, 1000.0], [$this->used($this->origin), $this->used($this->target)]);
    }

    public function test_edit_without_a_ledger_toasts_the_reason_and_leaves_no_trace(): void
    {
        $this->dropLedger();
        $before = $this->snapshot();

        Livewire::test(Edit::class, ['harvest' => $this->reception])
            ->set('total_weight', '1200')
            ->set('container_id', (string) $this->origin->id)
            ->call('save')
            ->assertDispatched('toast', fn ($name, $params) => $params['type'] === 'error'
                && str_contains($params['message'], 'libro de stock')
                && ! str_contains($params['message'], '#'));

        $this->assertSame($before, $this->snapshot());
    }

    // ─── Shared container ────────────────────────────────────────────────────

    public function test_a_rejected_operation_does_not_touch_another_harvest_of_the_same_container(): void
    {
        $other = $this->makeWineryReception(['container_id' => $this->origin->id, 'total_weight' => 300]);
        $this->corruptState(-50);
        $before = [$this->snapshot(), $this->snapshot($other)];

        $this->apiUpdate(['container_id' => $this->target->id])->assertStatus(422);

        $this->assertSame($before, [$this->snapshot(), $this->snapshot($other)]);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function assertNoLeak(string $body): void
    {
        $this->assertStringNotContainsString('Cuba secreta', $body);
        $this->assertStringNotContainsString('77', $body);
        $this->assertStringNotContainsString((string) $this->reception->id.' ', $body);
    }

    private function apiUpdate(array $payload)
    {
        Sanctum::actingAs($this->winery, ['*']);

        return $this->putJson("/api/v1/winery/grape-receptions/{$this->reception->id}", $payload);
    }

    private function assertApiRejects(array $payload, string $field): void
    {
        $before = $this->snapshot();

        $this->apiUpdate($payload)->assertStatus(422)->assertJsonValidationErrors([$field]);

        $this->assertSame($before, $this->snapshot());
    }

    private function assign()
    {
        return Livewire::test(Assign::class, ['harvest' => $this->reception->fresh()])
            ->set('container_id', (string) $this->target->id)
            ->call('save');
    }

    private function assertAssignRejects(string $reason): void
    {
        $before = $this->snapshot();
        Exceptions::fake();

        $component = $this->assign()->assertHasErrors(['container_id'])->assertNoRedirect();

        Exceptions::assertReported(fn (HarvestStockException $e) => str_contains($e->getMessage(), $reason));
        $this->assertStringContainsString('no se puede acreditar', $component->errors()->first('container_id'));
        $this->assertStringNotContainsString('#', $component->errors()->first('container_id'));
        $this->assertSame($before, $this->snapshot());
    }

    private function dropLedger(): void
    {
        HarvestStock::where('harvest_id', $this->reception->id)->delete();
    }

    private function corruptState(float $quantity): void
    {
        ContainerCurrentState::where('harvest_id', $this->reception->id)->update(['current_quantity' => $quantity]);
    }

    private function used(Container $container): float
    {
        return (float) $container->fresh()->used_capacity;
    }

    private function snapshot(?Harvest $harvest = null): array
    {
        $harvest = ($harvest ?? $this->reception)->fresh();

        return [
            'harvest' => [(float) $harvest->total_weight, $harvest->container_id],
            'used' => [$this->used($this->origin), $this->used($this->target)],
            'ledger' => HarvestStock::where('harvest_id', $harvest->id)->orderBy('id')->get()->toArray(),
            'states' => ContainerCurrentState::where('harvest_id', $harvest->id)->orderBy('id')->get()->toArray(),
            'history' => ContainerHistory::where('harvest_id', $harvest->id)->orderBy('id')->get()->toArray(),
        ];
    }
}
