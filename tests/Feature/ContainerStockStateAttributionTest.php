<?php

namespace Tests\Feature;

use App\Exceptions\HarvestStockException;
use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\ContainerHistory;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\ContainerStockService;
use Illuminate\Support\Facades\DB;
use Tests\Traits\CreatesDeliveryScenario;

/**
 * The stock of a harvest comes from its own ledger, never from the occupancy of a shared container.
 * State tuples are [current_quantity, available_qty, reserved_qty, sold_qty].
 */
class ContainerStockStateAttributionTest extends WineryTestCase
{
    use CreatesDeliveryScenario;

    private Container $a;

    private Container $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpScenario();
        $this->actingAs($this->winery);
        $this->a = $this->makeContainer();
        $this->b = $this->makeContainer();
    }

    public function test_reserving_a_harvest_without_state_seeds_only_its_own_stock(): void
    {
        [$x, $h] = [$this->harvest(), $this->harvest()];
        $this->dropState($h);
        $xState = $this->state($this->a, $x);

        $this->sell($h, 100, false);

        $this->assertSame([1000.0, 900.0, 100.0, 0.0], $this->state($this->a, $h), 'H must not absorb the grapes of X');
        $this->assertSame($xState, $this->state($this->a, $x));
        $this->assertSame(2000.0, $this->statesTotal($this->a));
        $this->assertSame([1000.0, 900.0, 100.0, 0.0], $this->ledger($h));
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->ledger($x));
        $this->assertSame(2000.0, $this->used($this->a));

        $this->transfer($h);

        $this->assertSame([1000.0, 1000.0], [$this->used($this->a), $this->used($this->b)]);
        $this->assertSame([1000.0, 900.0, 100.0, 0.0], $this->state($this->b, $h));
        $this->assertSame([0.0, 0.0, 0.0, 0.0], $this->state($this->a, $h));
        $this->assertSame($xState, $this->state($this->a, $x));
        $this->assertSame(['fill:1000', 'transfer:-1000'], $this->history($this->a, $h));
        $this->assertSame(['transfer:1000'], $this->history($this->b, $h));
        $this->assertSame(['fill:1000'], $this->history($this->a, $x));
        $this->assertSame(1000.0, (float) $h->fresh()->total_weight);
    }

    public function test_the_seed_is_the_harvest_share_of_the_container(): void
    {
        $this->harvest(['total_weight' => 400]);
        $h = $this->harvest(['total_weight' => 600]);
        $this->dropState($h);

        $this->sell($h, 100, false);

        $this->assertSame([600.0, 500.0, 100.0, 0.0], $this->state($this->a, $h));
    }

    public function test_a_partial_sale_before_the_state_exists_is_not_resurrected(): void
    {
        [$x, $h] = [$this->harvest(), $this->harvest()];
        $this->dropState($h);
        $this->sell($h, 400);

        $this->sell($h, 100, false);

        $this->assertSame([600.0, 500.0, 100.0, 400.0], $this->state($this->a, $h));
        $this->assertSame(1600.0, $this->used($this->a));
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($this->a, $x));
    }

    public function test_two_reservations_on_harvests_without_state_are_seeded_independently(): void
    {
        [$x, $h] = [$this->harvest(), $this->harvest()];
        $this->dropState($x);
        $this->dropState($h);

        $this->sell($x, 200, false);
        $this->sell($h, 100, false);

        $this->assertSame([1000.0, 800.0, 200.0, 0.0], $this->state($this->a, $x));
        $this->assertSame([1000.0, 900.0, 100.0, 0.0], $this->state($this->a, $h));
        $this->assertSame(2000.0, $this->statesTotal($this->a));
    }

    public function test_a_reservation_without_ledger_nor_state_is_rejected_without_side_effects(): void
    {
        $this->harvest();
        $h = $this->harvest();
        $this->dropState($h);
        HarvestStock::where('harvest_id', $h->id)->delete();

        $this->assertRejectedWithoutSideEffects(fn () => $this->service()->reserveStock($h, $this->item($h, 100)));
    }

    public function test_a_single_harvest_and_a_shared_one_move_only_their_own_stock(): void
    {
        $h = $this->harvest();
        $this->transfer($h);
        $this->assertSame([0.0, 1000.0], [$this->used($this->a), $this->used($this->b)]);

        $x = $this->harvest();
        $y = $this->harvest();
        $this->transfer($y);

        $this->assertSame([1000.0, 2000.0], [$this->used($this->a), $this->used($this->b)]);
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($this->a, $x));
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($this->b, $h), 'the shared destination keeps H');
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($this->b, $y));
    }

    public function test_a_shared_harvest_without_state_moves_its_ledger_remainder(): void
    {
        [$x, $h] = [$this->harvest(), $this->harvest()];
        $this->dropState($h);
        $this->sell($h, 400);

        $this->transfer($h);

        $this->assertSame([1000.0, 600.0], [$this->used($this->a), $this->used($this->b)]);
        $this->assertSame([600.0, 600.0, 0.0, 0.0], $this->state($this->b, $h));
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($this->a, $x));
        $this->assertSame([1000.0, 600.0, 0.0, 400.0], $this->ledger($h));
    }

    public function test_a_fully_sold_harvest_without_state_moves_exactly_nothing(): void
    {
        [$x, $h] = [$this->harvest(), $this->harvest()];
        $this->dropState($h);
        $this->sell($h, 1000);

        $this->transfer($h);

        $this->assertSame([1000.0, 0.0], [$this->used($this->a), $this->used($this->b)]);
        $this->assertSame([0.0, 0.0, 0.0, 0.0], $this->state($this->b, $h));
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($this->a, $x));
    }

    public function test_weight_adjustment_before_and_after_a_transfer_keeps_the_books(): void
    {
        [$x, $h] = [$this->harvest(), $this->harvest()];
        $this->dropState($h);

        $h->fresh()->update(['total_weight' => 1200]);
        $this->transfer($h);

        $this->assertSame([1000.0, 1200.0], [$this->used($this->a), $this->used($this->b)]);
        $this->assertSame([1200.0, 1200.0, 0.0, 0.0], $this->state($this->b, $h));

        $h->fresh()->update(['total_weight' => 900]);

        $this->assertSame([1000.0, 900.0], [$this->used($this->a), $this->used($this->b)]);
        $this->assertSame([900.0, 900.0, 0.0, 0.0], $this->state($this->b, $h));
        $this->assertSame([900.0, 900.0, 0.0, 0.0], $this->ledger($h));
        $this->assertSame([1000.0, 1000.0, 0.0, 0.0], $this->state($this->a, $x));
    }

    public function test_a_full_destination_is_rejected_and_the_retry_moves_the_stock_once(): void
    {
        [, $h] = [$this->harvest(), $this->harvest()];
        $this->dropState($h);
        $this->sell($h, 100, false);
        $this->b->update(['capacity' => 900]);

        $this->assertRejectedWithoutSideEffects(fn () => $this->transfer($h));

        $this->b->update(['capacity' => 1000]);
        $this->transfer($h);

        $this->assertSame([1000.0, 1000.0], [$this->used($this->a), $this->used($this->b)]);
        $this->assertSame(['transfer:1000'], $this->history($this->b, $h));
    }

    public function test_a_negative_remainder_is_rejected_without_side_effects(): void
    {
        $this->harvest();
        $h = $this->harvest();
        $this->dropState($h);
        HarvestStock::where('harvest_id', $h->id)->update(['sold_qty' => 1100]);

        $this->assertRejectedWithoutSideEffects(fn () => $this->transfer($h));
    }

    public function test_rounding_below_the_column_precision_is_accepted(): void
    {
        $h = $this->harvest();
        HarvestStock::where('harvest_id', $h->id)->update(['quantity_after' => 1000.001]);
        $this->dropState($h);

        $this->transfer($h);

        $this->assertSame(1000.0, $this->used($this->b));
    }

    public function test_a_remainder_larger_than_the_free_share_is_rejected(): void
    {
        $this->harvest();
        $h = $this->harvest();
        $this->dropState($h);
        $this->a->update(['used_capacity' => 1999.99]);

        $this->assertRejectedWithoutSideEffects(fn () => $this->transfer($h));
    }

    public function test_an_inflated_state_cannot_take_the_stock_of_a_harvest_with_state(): void
    {
        $this->harvest();
        $h = $this->harvest();
        ContainerCurrentState::where('harvest_id', $h->id)->update(['current_quantity' => 2000]);

        $this->assertRejectedWithoutSideEffects(fn () => $this->transfer($h));
    }

    public function test_an_inflated_state_cannot_take_the_stock_of_a_harvest_without_state(): void
    {
        $x = $this->harvest();
        $h = $this->harvest();
        ContainerCurrentState::where('harvest_id', $h->id)->update(['current_quantity' => 2000]);
        $this->dropState($x);

        $this->assertRejectedWithoutSideEffects(fn () => $this->transfer($h));
        $this->assertRejectedWithoutSideEffects(fn () => $h->fresh()->update(['total_weight' => 500]));
    }

    public function test_a_cancelled_reception_no_longer_claims_container_stock(): void
    {
        [$x, $h] = [$this->harvest(), $this->harvest()];
        $x->update(['status' => 'cancelled']);
        $this->dropState($x);

        $this->transfer($h);

        $this->assertSame([0.0, 1000.0], [$this->used($this->a), $this->used($this->b)]);
    }

    public function test_public_messages_are_translated_in_every_language_and_carry_no_identifiers(): void
    {
        $factories = [HarvestStockException::capacity(...), HarvestStockException::unaccountable(...)];

        foreach ($factories as $make) {
            app()->setLocale('es');
            $spanish = $make('internal #99')->publicMessage;

            foreach (['en', 'ca', 'eu', 'gl'] as $locale) {
                app()->setLocale($locale);
                $message = $make('internal #99')->publicMessage;

                $this->assertNotSame($spanish, $message, "Missing {$locale} translation");
                $this->assertStringNotContainsString('#', $message);
            }
        }
    }

    private function service(): ContainerStockService
    {
        return app(ContainerStockService::class);
    }

    private function harvest(array $attrs = []): Harvest
    {
        return $this->makeWineryReception($attrs + ['container_id' => $this->a->id]);
    }

    private function dropState(Harvest $harvest): void
    {
        ContainerCurrentState::where('harvest_id', $harvest->id)->delete();
    }

    private function transfer(Harvest $harvest): void
    {
        $harvest->fresh()->update(['container_id' => $this->b->id]);
    }

    private function item(Harvest $harvest, float $quantity, bool $delivered = false): InvoiceItem
    {
        $invoice = Invoice::factory()->create([
            'user_id' => $this->winery->id,
            'delivery_status' => $delivered ? 'delivered' : 'pending',
        ]);

        return InvoiceItem::factory()->make([
            'invoice_id' => $invoice->id, 'harvest_id' => $harvest->id,
            'quantity' => $quantity, 'concept_type' => 'harvest',
        ]);
    }

    private function sell(Harvest $harvest, float $quantity, bool $delivered = true): void
    {
        $this->item($harvest, $quantity, $delivered)->save();
    }

    private function assertRejectedWithoutSideEffects(\Closure $operation): void
    {
        $before = $this->snapshot();

        try {
            $operation();
            $this->fail('The operation should have been rejected.');
        } catch (HarvestStockException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    private function snapshot(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            ['harvests', 'harvest_stocks', 'container_current_states', 'containers', 'container_histories', 'invoice_items'],
        );
    }

    private function used(Container $container): float
    {
        return (float) $container->fresh()->used_capacity;
    }

    private function statesTotal(Container $container): float
    {
        return (float) ContainerCurrentState::where('container_id', $container->id)->sum('current_quantity');
    }

    private function state(Container $container, Harvest $harvest): ?array
    {
        $state = ContainerCurrentState::where('container_id', $container->id)->where('harvest_id', $harvest->id)->first();

        return $state ? [(float) $state->current_quantity, (float) $state->available_qty, (float) $state->reserved_qty, (float) $state->sold_qty] : null;
    }

    private function history(Container $container, Harvest $harvest): array
    {
        return ContainerHistory::where('container_id', $container->id)->where('harvest_id', $harvest->id)->orderBy('id')
            ->get()->map(fn ($row) => $row->operation_type.':'.(float) $row->quantity)->all();
    }

    private function ledger(Harvest $harvest): array
    {
        $stock = HarvestStock::where('harvest_id', $harvest->id)->orderByDesc('id')->first();

        return [(float) $stock->quantity_after, (float) $stock->available_qty, (float) $stock->reserved_qty, (float) $stock->sold_qty];
    }
}
