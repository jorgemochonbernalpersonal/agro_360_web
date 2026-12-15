<?php

namespace Tests\Feature;

use App\Exceptions\StockConcurrencyException;
use App\Models\Container;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\ContainerStockService;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Traits\CreatesDeliveryScenario;

class InvoiceStockLockTest extends WineryTestCase
{
    use CreatesDeliveryScenario;

    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpScenario();
        $this->actingAs($this->winery);
        $this->container = $this->makeContainer();
    }

    public function test_delivery_locks_every_harvest_and_container_before_the_first_ledger_read(): void
    {
        [$first, $second] = [$this->harvest(), $this->harvest()];
        $invoice = $this->invoiceFor([$second, $first, $second]);
        $queries = $this->record();

        $invoice->update(['delivery_status' => 'delivered']);

        $locks = array_values(array_filter($queries->getArrayCopy(), fn (array $q) => str_contains($q['sql'], 'for update')));
        $this->assertSame(['invoices', 'harvests', 'harvests', 'containers'], array_map($this->table(...), array_slice($locks, 0, 4)));
        $this->assertSame([$first->id, $second->id], [$locks[1]['bindings'][0], $locks[2]['bindings'][0]]);
        $this->assertSame(1700.0, (float) $this->container->fresh()->used_capacity);
    }

    public function test_invoice_without_harvest_lines_locks_no_inventory(): void
    {
        $invoice = $this->invoiceFor([]);
        InvoiceItem::factory()->make(['invoice_id' => $invoice->id, 'harvest_id' => null])->saveQuietly();
        $queries = $this->record();

        $invoice->update(['delivery_status' => 'delivered']);

        $this->assertEmpty(array_filter(
            $queries->getArrayCopy(),
            fn (array $q) => str_contains($q['sql'], 'for update') && preg_match('/from `(harvests|containers|harvest_stocks)`/', $q['sql'])
        ));
    }

    public function test_deadlock_during_delivery_reverts_everything_with_a_public_message(): void
    {
        $invoice = $this->invoiceFor([$this->harvest(), $this->harvest()]);
        $ledgerRows = HarvestStock::count();
        $this->failOnSecond('insert into `harvest_stocks`', new PDOException('Deadlock found when trying to get lock'));

        try {
            DB::transaction(fn () => $invoice->update(['delivery_status' => 'delivered']));
            $this->fail('The delivery should not succeed.');
        } catch (StockConcurrencyException $e) {
            $this->assertStringNotContainsString('Deadlock', $e->getMessage());
        }

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertSame($ledgerRows, HarvestStock::count());
        $this->assertSame(2000.0, (float) $this->container->fresh()->used_capacity);
    }

    public function test_failed_release_keeps_the_invoice_and_its_reservations(): void
    {
        [$first, $second] = [$this->harvest(), $this->harvest()];
        $invoice = $this->invoiceFor([$first, $second]);
        $ledgerRows = HarvestStock::count();
        $this->failOnSecond('insert into `harvest_stocks`', new \RuntimeException('forced'));

        try {
            $invoice->delete();
            $this->fail('The deletion should not succeed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('forced', $e->getMessage());
        }

        $this->assertNotNull(Invoice::find($invoice->id));
        $this->assertSame($ledgerRows, HarvestStock::count());
    }

    private function harvest(): Harvest
    {
        return $this->makeWineryReception(['container_id' => $this->container->id]);
    }

    private function invoiceFor(array $harvests): Invoice
    {
        $invoice = Invoice::factory()->create(['user_id' => $this->winery->id, 'status' => 'draft', 'payment_status' => 'unpaid', 'delivery_status' => 'pending']);

        foreach ($harvests as $harvest) {
            $item = InvoiceItem::factory()->make(['invoice_id' => $invoice->id, 'harvest_id' => $harvest->id, 'quantity' => 100]);
            $item->saveQuietly();
            app(ContainerStockService::class)->reserveStock($harvest, $item);
        }

        return $invoice;
    }

    private function record(): \ArrayObject
    {
        $queries = new \ArrayObject;
        DB::listen(fn ($query) => $queries->append(['sql' => $query->sql, 'bindings' => $query->bindings]));

        return $queries;
    }

    private function table(array $query): string
    {
        preg_match('/from `(\w+)`/', $query['sql'], $matches);

        return $matches[1] ?? '';
    }

    private function failOnSecond(string $needle, \Throwable $error): void
    {
        $seen = 0;
        DB::listen(function ($query) use ($needle, $error, &$seen) {
            if (str_contains($query->sql, $needle) && ++$seen === 2) {
                throw $error;
            }
        });
    }
}
