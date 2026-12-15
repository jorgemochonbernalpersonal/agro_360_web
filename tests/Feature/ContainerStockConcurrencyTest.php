<?php

namespace Tests\Feature;

use App\Exceptions\StockConcurrencyException;
use App\Livewire\Winery\Harvest\Reception\Assign;
use App\Livewire\Winery\Harvest\Reception\Edit;
use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\ContainerHistory;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\ContainerStockService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PDOException;
use Tests\Traits\CreatesDeliveryScenario;

/**
 * Locking contract of the stock operations and how a concurrency conflict reaches the user.
 * Real two-connection races cannot run inside the wrapping test transaction; these tests pin
 * the statements and the sequential effects that keep those races safe.
 */
class ContainerStockConcurrencyTest extends WineryTestCase
{
    use CreatesDeliveryScenario;

    private const MESSAGE = 'La operación no se pudo completar porque las existencias cambiaban a la vez. Inténtalo de nuevo.';

    private Container $a;

    private Container $b;

    private Container $c;

    private Harvest $harvest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpScenario();
        $this->actingAs($this->winery);
        [$this->a, $this->b, $this->c] = [$this->makeContainer(), $this->makeContainer(), $this->makeContainer()];
        $this->harvest = $this->makeWineryReception(['container_id' => $this->a->id]);
    }

    public function test_container_states_are_only_locked_by_primary_key(): void
    {
        $this->makeWineryReception(['container_id' => $this->a->id]);
        $stateless = $this->makeWineryReception(['container_id' => $this->a->id]);
        ContainerCurrentState::where('harvest_id', $stateless->id)->delete();

        $queries = $this->queries(function () use ($stateless) {
            $this->move($this->harvest, $this->b);
            $this->move($stateless, $this->c);
        });

        $locks = array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'from `container_current_states`')
            && str_contains($sql, 'for update')));

        $this->assertNotEmpty($locks);
        foreach ($locks as $sql) {
            $this->assertStringContainsString('where `container_current_states`.`id` = ?', $sql);
        }
    }

    public function test_every_ledger_operation_locks_the_harvest_before_its_ledger(): void
    {
        $item = $this->item(100);
        $service = app(ContainerStockService::class);

        foreach ([
            'reserve' => fn () => $service->reserveStock($this->harvest, $item),
            'confirm' => fn () => $service->confirmSale($this->harvest, $item),
            'revert' => fn () => $service->revertSaleToReservation($this->harvest, $item),
            'unreserve' => fn () => $service->unreserveStock($this->harvest, $item),
            'transfer' => fn () => $this->move($this->harvest, $this->b),
        ] as $name => $operation) {
            $locks = array_values(array_filter($this->queries($operation), fn (string $sql) => str_contains($sql, 'for update')));

            $this->assertStringContainsString('from `harvests`', $locks[0], "{$name} must lock the harvest first");
        }
    }

    public function test_a_sale_follows_the_harvest_to_its_current_container(): void
    {
        $item = $this->item(400);
        $stale = $this->harvest->fresh();
        app(ContainerStockService::class)->reserveStock($stale, $item);
        $this->move($this->harvest, $this->b);

        app(ContainerStockService::class)->confirmSale($stale, $item);

        $this->assertSame([0.0, 600.0], [$this->used($this->a), $this->used($this->b)]);
        $this->assertSame(600.0, $this->stateQuantity($this->b));
    }

    public function test_a_transfer_from_a_stale_origin_is_rejected_without_side_effects(): void
    {
        $stale = $this->harvest->fresh();
        $this->move($this->harvest, $this->b);
        $before = $this->snapshot();

        try {
            $stale->update(['container_id' => $this->c->id]);
            $this->fail('A transfer computed from an outdated origin must be rejected.');
        } catch (StockConcurrencyException $e) {
            $this->assertSame(self::MESSAGE, $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot());
    }

    /**
     * A faked deadlock cannot roll back inside the wrapping test transaction, so these three tests
     * only pin the public answer; rollback needs a real deadlock on two connections.
     */
    public function test_assign_reports_a_deadlock_without_sql(): void
    {
        $this->deadlockOn('insert into `container_histories`');

        $component = Livewire::test(Assign::class, ['harvest' => $this->harvest->fresh()])
            ->set('container_id', (string) $this->b->id)
            ->call('save')
            ->assertHasErrors(['container_id'])
            ->assertNoRedirect();

        $this->assertSame(self::MESSAGE, $component->errors()->first('container_id'));
    }

    public function test_assign_does_not_hide_other_database_errors(): void
    {
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'insert into `container_histories`')) {
                throw new QueryException('mariadb', $query->sql, [], new PDOException('Unknown column'));
            }
        });

        $this->expectException(QueryException::class);

        Livewire::test(Assign::class, ['harvest' => $this->harvest->fresh()])
            ->set('container_id', (string) $this->b->id)
            ->call('save');
    }

    public function test_edit_toasts_a_deadlock_without_sql(): void
    {
        $this->deadlockOn('insert into `container_histories`');

        Livewire::test(Edit::class, ['harvest' => $this->harvest->fresh()])
            ->set('container_id', (string) $this->b->id)
            ->call('save')
            ->assertDispatched('toast', fn ($name, $params) => $params['type'] === 'error'
                && $params['message'] === self::MESSAGE);
    }

    public function test_api_update_answers_409_to_a_deadlock(): void
    {
        $this->deadlockOn('insert into `container_histories`');
        Sanctum::actingAs($this->winery, ['*']);

        $response = $this->putJson("/api/v1/winery/grape-receptions/{$this->harvest->id}", ['container_id' => $this->b->id]);

        $response->assertStatus(409);
        $this->assertSame(self::MESSAGE, $response->json('message'));
        $this->assertStringNotContainsString('SQL', $response->getContent());
    }

    public function test_the_conflict_message_is_translated(): void
    {
        foreach (['en', 'ca', 'eu', 'gl'] as $locale) {
            $this->assertTrue(Lang::hasForLocale(self::MESSAGE, $locale), "Missing {$locale} translation");
        }
        $this->assertTrue(Lang::hasForLocale(self::MESSAGE, 'es'));
    }

    private function deadlockOn(string $prefix): void
    {
        DB::listen(function ($query) use ($prefix) {
            if (str_starts_with($query->sql, $prefix)) {
                throw new QueryException('mariadb', $query->sql, [], new PDOException(
                    'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock'
                ));
            }
        });
    }

    private function queries(\Closure $operation): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $operation();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }

    private function move(Harvest $harvest, Container $to): void
    {
        $harvest->fresh()->update(['container_id' => $to->id]);
    }

    private function item(float $quantity): InvoiceItem
    {
        $invoice = Invoice::factory()->create(['user_id' => $this->winery->id, 'delivery_status' => 'pending']);
        $item = InvoiceItem::factory()->make(['invoice_id' => $invoice->id, 'harvest_id' => $this->harvest->id, 'quantity' => $quantity]);
        $item->saveQuietly();

        return $item;
    }

    private function used(Container $container): float
    {
        return (float) $container->fresh()->used_capacity;
    }

    private function stateQuantity(Container $container): float
    {
        return (float) ContainerCurrentState::where('container_id', $container->id)
            ->where('harvest_id', $this->harvest->id)
            ->value('current_quantity');
    }

    private function snapshot(): array
    {
        return [
            $this->harvest->fresh()->container_id,
            [$this->used($this->a), $this->used($this->b), $this->used($this->c)],
            [$this->stateQuantity($this->a), $this->stateQuantity($this->b), $this->stateQuantity($this->c)],
            HarvestStock::where('harvest_id', $this->harvest->id)->count(),
            ContainerHistory::where('harvest_id', $this->harvest->id)->count(),
        ];
    }
}
