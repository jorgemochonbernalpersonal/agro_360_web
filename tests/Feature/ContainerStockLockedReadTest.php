<?php

namespace Tests\Feature;

use App\Models\Container;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Services\ContainerStockService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Traits\CreatesDeliveryScenario;

/**
 * Under REPEATABLE READ a plain SELECT can return a snapshot older than a row read FOR UPDATE.
 * Capacity must therefore be checked on the locked row: the destination container is never
 * re-read without a lock before it is written.
 */
class ContainerStockLockedReadTest extends WineryTestCase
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
        $this->origin = $this->makeContainer();
        $this->target = $this->makeContainer(['capacity' => 1500]);
        $this->reception = $this->makeWineryReception(['container_id' => $this->origin->id]);
    }

    public function test_transfer_checks_capacity_on_the_locked_destination_row(): void
    {
        $queries = $this->recordQueries(fn () => app(ContainerStockService::class)
            ->transferContainer($this->reception, $this->origin->id, $this->target->id));

        $this->assertNoUnlockedReadOfDestinationBeforeWrite($queries);
        $this->assertSame(1000.0, (float) $this->target->fresh()->used_capacity);
    }

    public function test_adjust_and_transfer_checks_capacity_on_the_locked_destination_row(): void
    {
        $queries = $this->recordQueries(fn () => app(ContainerStockService::class)
            ->adjustAndTransfer($this->reception, 1000, 1500, $this->origin->id, $this->target->id));

        $this->assertNoUnlockedReadOfDestinationBeforeWrite($queries);
        $this->assertSame(1500.0, (float) $this->target->fresh()->used_capacity);
    }

    public function test_transfer_beyond_capacity_rolls_back_and_succeeds_on_retry(): void
    {
        $this->target->update(['capacity' => 900]);
        $service = app(ContainerStockService::class);
        $ledgerRows = HarvestStock::count();

        try {
            $service->transferContainer($this->reception, $this->origin->id, $this->target->id);
            $this->fail('The transfer should have been rejected.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('capacidad', $e->getMessage());
        }

        $this->assertSame([1000.0, 0.0], $this->used());
        $this->assertSame($ledgerRows, HarvestStock::count());

        $this->target->update(['capacity' => 1000]);
        $service->transferContainer($this->reception, $this->origin->id, $this->target->id);

        $this->assertSame([0.0, 1000.0], $this->used());
    }

    private function used(): array
    {
        return [(float) $this->origin->fresh()->used_capacity, (float) $this->target->fresh()->used_capacity];
    }

    /** @return array<int, array{sql: string, bindings: array<int, mixed>}> */
    private function recordQueries(\Closure $operation): array
    {
        $this->assertNotNull(Auth::id());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $operation();
        DB::disableQueryLog();

        return array_map(fn ($q) => ['sql' => strtolower($q['query']), 'bindings' => $q['bindings']], DB::getQueryLog());
    }

    private function assertNoUnlockedReadOfDestinationBeforeWrite(array $queries): void
    {
        $locked = false;

        foreach ($queries as $query) {
            $sql = $query['sql'];
            $isDestination = str_contains($sql, '`containers`') && in_array($this->target->id, $query['bindings']);

            if (! $isDestination) {
                continue;
            }

            if (str_starts_with($sql, 'update')) {
                $this->assertTrue($locked, 'The destination was written without being locked first.');

                return;
            }

            $this->assertStringContainsString('for update', $sql, 'Unlocked read of the destination container: '.$sql);
            $locked = true;
        }

        $this->fail('The destination container was never written.');
    }
}
