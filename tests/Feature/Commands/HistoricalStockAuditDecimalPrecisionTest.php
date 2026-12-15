<?php

namespace Tests\Feature\Commands;

use App\Services\InventoryAudit\StockQuantity;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuditLab;
use Tests\TestCase;
use Tests\Traits\UsesAuditLab;

/**
 * AUD-STOCK-02A · fractional quantities accumulated over many movements keep exact thousandths.
 * Expected values are computed here with integer thousandths, never with floats.
 */
class HistoricalStockAuditDecimalPrecisionTest extends TestCase
{
    use RefreshDatabase;
    use UsesAuditLab;

    private ConnectionInterface $db;

    private int $tick = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuditLab();
        $this->db = AuditLab::seed();
    }

    protected function tearDown(): void
    {
        $this->tearDownAuditLab();
        parent::tearDown();
    }

    public function test_many_fractional_reservations_accumulate_exactly_and_raise_no_finding(): void
    {
        $this->harvest(1, 1);
        $state = $this->ledger(1, 1, null, null, 'initial', 1_000_000, ['av' => 1_000_000]);
        for ($i = 1; $i <= 400; $i++) {
            $invoice = $this->invoice($i, 'pending');
            $item = $this->item($i, $invoice, 1, 7);
            $state = $this->ledger(1, 1, $item, 3, 'reserve', 0, ['av' => -7, 'rs' => 7], $state);
        }
        $this->assertSame(2_800, $state['rs']);
        $this->db->table('container_current_states')->insert(['container_id' => 1, 'harvest_id' => 1, 'current_quantity' => '1000.000', 'available_qty' => 0, 'reserved_qty' => 0, 'sold_qty' => 0, 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->db->table('containers')->where('id', 1)->update(['used_capacity' => 1000]);

        $report = $this->report();

        $this->assertCount(400, $report['findings']);
        $this->assertSame(['RESERVATION_ONLY'], array_values(array_unique(array_column($report['findings'], 'code'))));
        $this->assertSame(['LEGITIMATE_OPERATION'], array_values(array_unique(array_column($report['findings'], 'category'))));
        $this->assertSame('0.000', $report['summary']['reservation_deficit_kg']);
        $this->assertTrue($report['meta']['completeness']['complete']);
    }

    public function test_a_fractional_reservation_deficit_is_exact_and_independent_of_the_batch_size(): void
    {
        $quantities = [12_347, 8_113, 9_771];
        $this->harvest(2, 2);
        $state = $this->ledger(2, 2, null, null, 'initial', 1_000_000, ['av' => 1_000_000]);
        $lines = [];
        foreach ($quantities as $i => $quantity) {
            $invoice = $this->invoice(1000 + $i, $i === 0 ? 'delivered' : 'pending');
            $item = $this->item(1000 + $i, $invoice, 2, $quantity, $i === 0 ? 'delivered' : 'pending');
            $state = $this->ledger(2, 2, $item, 3, 'reserve', 0, ['av' => -$quantity, 'rs' => $quantity], $state);
            $lines[] = [$item, $invoice];
        }
        [$item, $invoice] = $lines[0];
        $state = $this->ledger(2, null, null, null, 'sale', 0, ['rs' => -$quantity = $quantities[0], 'sd' => $quantities[0]], $state, "Entregado en factura #{$invoice}", (string) $invoice);
        $state = $this->ledger(2, 2, $item, 3, 'sale', 0, ['rs' => -$quantities[0], 'sd' => $quantities[0]], $state, "Venta confirmada - Factura #F{$invoice} aprobada", 'F'.$invoice);
        $this->db->table('container_histories')->insert(['container_id' => 2, 'harvest_id' => 2, 'operation_type' => 'sale', 'quantity' => '-'.StockQuantity::kg($quantities[0]), 'start_date' => $this->stamp(), 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->db->table('container_current_states')->insert(['container_id' => 2, 'harvest_id' => 2, 'current_quantity' => StockQuantity::kg(1_000_000 - $quantities[0]), 'available_qty' => 0, 'reserved_qty' => 0, 'sold_qty' => 0, 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->db->table('containers')->where('id', 2)->update(['used_capacity' => 987]);

        $reports = [];
        foreach ([1, 2, 500] as $chunk) {
            $report = $this->report(['--chunk' => $chunk, '--harvest' => 2]);
            unset($report['meta']['executed_at']);
            $reports[$chunk] = $report;
        }

        $codes = array_column($reports[500]['findings'], 'code');
        $this->assertContains('RESERVATION_DEFICIT', $codes);
        $deficits = array_values(array_filter(array_column($reports[500]['findings'], 'reservation_deficit_kg')));
        $this->assertSame([StockQuantity::kg($quantities[0])], $deficits);
        $this->assertSame(StockQuantity::kg($quantities[0]), $reports[500]['summary']['reservation_deficit_kg']);
        $this->assertSame($reports[500], $reports[1]);
        $this->assertSame($reports[500], $reports[2]);
    }

    /** @return array{av: int, rs: int, sd: int, after: int} */
    private function ledger(int $h, ?int $c, ?int $item, ?int $user, string $type, int $change, array $delta, ?array $state = null, ?string $notes = null, ?string $reference = null): array
    {
        $state ??= ['av' => 0, 'rs' => 0, 'sd' => 0, 'after' => 0];
        $state['after'] += $change;
        foreach (['av', 'rs', 'sd'] as $key) {
            $state[$key] += $delta[$key] ?? 0;
        }
        $this->db->table('harvest_stocks')->insert(['harvest_id' => $h, 'container_id' => $c, 'user_id' => $user, 'invoice_item_id' => $item, 'movement_type' => $type,
            'quantity_change' => StockQuantity::kg($change), 'quantity_after' => StockQuantity::kg($state['after']), 'available_qty' => StockQuantity::kg($state['av']),
            'reserved_qty' => StockQuantity::kg($state['rs']), 'sold_qty' => StockQuantity::kg($state['sd']), 'gifted_qty' => 0, 'lost_qty' => 0, 'notes' => $notes,
            'reference_number' => $reference, 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);

        return $state;
    }

    private function harvest(int $id, int $container): void
    {
        $this->db->table('containers')->insert(['id' => $container, 'user_id' => 500, 'name' => 'Depósito', 'capacity' => 100000, 'used_capacity' => 0, 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->db->table('harvests')->insert(['id' => $id, 'winery_id' => 500, 'container_id' => $container, 'harvest_start_date' => '2025-09-01', 'total_weight' => 1000, 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
    }

    private function invoice(int $id, string $delivery): int
    {
        $this->db->table('invoices')->insert(['id' => $id, 'user_id' => 3, 'invoice_type' => 'harvest_sale', 'invoice_number' => 'F'.$id, 'status' => 'draft', 'payment_status' => 'unpaid', 'delivery_status' => $delivery, 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);

        return $id;
    }

    private function item(int $id, int $invoice, int $harvest, int $milli, string $delivery = 'pending'): int
    {
        $kg = StockQuantity::kg($milli);
        $this->db->table('invoice_items')->insert(['id' => $id, 'invoice_id' => $invoice, 'harvest_id' => $harvest, 'name' => 'Uva', 'quantity' => $kg, 'unit_price' => 1, 'subtotal' => $kg, 'total' => $kg, 'delivery_status' => $delivery, 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);

        return $id;
    }

    private function stamp(): string
    {
        return date('Y-m-d H:i:s', strtotime('2025-09-01 00:00:00') + (++$this->tick));
    }
}
