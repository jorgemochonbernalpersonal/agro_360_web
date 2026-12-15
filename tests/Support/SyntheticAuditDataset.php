<?php

namespace Tests\Support;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * Reproducible synthetic history for the isolated-audit tests and the performance runs.
 *
 * The expected findings of each archetype come from the domain rules written down in the
 * AUD-STOCK-01 document (what the 6cd6d5a1 code left behind), not from the classifier. It writes
 * only to a disposable audit_lab_* database and is not part of the audit command.
 */
final class SyntheticAuditDataset
{
    private const WEIGHTS = ['legit_single' => 18, 'legit_equal_pair' => 8, 'pending_only' => 18, 'double_ledger' => 8, 'no_physical' => 6,
        'deficit_three' => 4, 'no_ledger' => 3, 'multi_line' => 8, 'cancelled' => 6, 'shared_container' => 6, 'no_sales' => 15];

    /** @var array<int, list<string>> harvest id => codes expected apart from legitimate operations */
    public array $expected = [];

    /** @var array<string, int> */
    public array $archetypes = [];

    /** @var array<string, int> */
    public array $rows = ['harvests' => 0, 'invoices' => 0, 'items' => 0, 'ledger' => 0, 'histories' => 0, 'states' => 0, 'containers' => 0];

    /** @var array<string, list<array<string, mixed>>> */
    private array $buffer = [];

    private int $harvestId = 0;

    private int $containerId = 0;

    private int $invoiceId = 0;

    private int $itemId = 0;

    private int $tick = 0;

    /** @var array<int, int> container id => used capacity */
    private array $containers = [];

    public function __construct(private readonly ConnectionInterface $db, private readonly int $seed, private readonly int $wineries = 1)
    {
        if (! str_starts_with((string) $db->getDatabaseName(), 'audit_lab_') || ! $db->getSchemaBuilder()->hasTable('audit_copy_marker')) {
            throw new RuntimeException('El generador sintético solo escribe en bases audit_lab_* con marca de copia.');
        }
    }

    public function generate(int $harvests): void
    {
        mt_srand($this->seed);
        $pool = [];
        foreach (self::WEIGHTS as $name => $weight) {
            array_push($pool, ...array_fill(0, $weight, $name));
        }
        while ($this->rows['harvests'] < $harvests) {
            $type = $pool[mt_rand(0, count($pool) - 1)];
            $this->archetypes[$type] = ($this->archetypes[$type] ?? 0) + 1;
            $this->{'build'.str_replace('_', '', ucwords($type, '_'))}();
        }
        $this->flush();
    }

    /** @return array{harvests: int, expected_flagged_harvests: int} */
    public function summary(): array
    {
        return ['harvests' => $this->rows['harvests'], 'expected_flagged_harvests' => count(array_filter($this->expected))];
    }

    private function buildLegitSingle(): void
    {
        [$h, $c, $s] = $this->harvest(1000);
        $invoice = $this->invoice($s, 'delivered');
        $item = $this->item($invoice, $h, 400, 'delivered');
        $state = $this->reception($h, $c, 1000);
        $this->reserve($state, $h, $c, $s, $item, 400);
        $this->sale($state, $h, $c, $s, $item, $invoice, 400);
        $this->exit($h, $c, 400);
        $this->state($h, $c, 600);
    }

    private function buildLegitEqualPair(): void
    {
        [$h, $c, $s] = $this->harvest(1000);
        $state = $this->reception($h, $c, 1000);
        $invoices = [];
        foreach ([1, 2] as $_) {
            $invoice = $this->invoice($s, 'delivered');
            $item = $this->item($invoice, $h, 300, 'delivered');
            $this->reserve($state, $h, $c, $s, $item, 300);
            $invoices[] = [$item, $invoice];
        }
        foreach ($invoices as [$item, $invoice]) {
            $this->sale($state, $h, $c, $s, $item, $invoice, 300);
        }
        $this->exit($h, $c, 300);
        $this->exit($h, $c, 300);
        $this->state($h, $c, 400);
    }

    private function buildPendingOnly(): void
    {
        [$h, $c, $s] = $this->harvest(1000);
        $state = $this->reception($h, $c, 1000);
        $item = $this->item($this->invoice($s, 'pending'), $h, 400, 'pending');
        $this->reserve($state, $h, $c, $s, $item, 400);
        $this->state($h, $c, 1000);
    }

    private function buildDoubleLedger(): void
    {
        [$h, $c, $s] = $this->harvest(1000);
        $this->legacyDelivery($h, $c, $s, [400, 400]);
        $this->expected[$h] = ['DOUBLE_LEDGER_SALE', 'RESERVATION_DEFICIT'];
    }

    private function buildNoPhysical(): void
    {
        [$h, $c, $s] = $this->harvest(1000);
        $this->legacyDelivery($h, $c, $s, [400]);
        $this->expected[$h] = ['LEDGER_SALE_PHYSICAL_NOT_REMOVED'];
    }

    private function buildDeficitThree(): void
    {
        [$h, $c, $s] = $this->harvest(1000);
        $this->legacyDelivery($h, $c, $s, [300, 300, 300]);
        $this->expected[$h] = ['DOUBLE_LEDGER_SALE', 'RESERVATION_DEFICIT'];
    }

    private function buildNoLedger(): void
    {
        [$h, , $s] = $this->harvest(1000);
        $this->item($this->invoice($s, 'pending'), $h, 400, 'pending');
        $this->expected[$h] = ['NO_LEDGER', 'NO_RESERVATION_RECORD'];
    }

    private function buildMultiLine(): void
    {
        [$h, $c, $s] = $this->harvest(1000);
        $state = $this->reception($h, $c, 1000);
        $invoice = $this->invoice($s, 'pending');
        foreach ([200, 250] as $quantity) {
            $this->reserve($state, $h, $c, $s, $this->item($invoice, $h, $quantity, 'pending'), $quantity);
        }
        $this->state($h, $c, 1000);
    }

    private function buildCancelled(): void
    {
        [$h, $c, $s] = $this->harvest(1000);
        $state = $this->reception($h, $c, 1000);
        $item = $this->item($this->invoice($s, 'pending', 'cancelled'), $h, 400, 'pending');
        $this->reserve($state, $h, $c, $s, $item, 400);
        $this->ledger($state, $h, $c, $s, $item, 'unreserve', ['av' => 400, 'rs' => -400]);
        $this->state($h, $c, 1000);
    }

    private function buildSharedContainer(): void
    {
        [$h1, $c, $s] = $this->harvest(500);
        [$h2] = $this->harvest(500, $c);
        foreach ([$h1, $h2] as $h) {
            $state = $this->reception($h, $c, 500);
            $this->reserve($state, $h, $c, $s, $this->item($this->invoice($s, 'pending'), $h, 100, 'pending'), 100);
            $this->state($h, $c, 500);
        }
    }

    private function buildNoSales(): void
    {
        [$h, $c] = $this->harvest(1000);
        $this->reception($h, $c, 1000);
        $this->state($h, $c, 1000);
    }

    /** What 6cd6d5a1 wrote: the screen row for every line, then the observer row only while reservations allowed it. */
    /** @param list<int> $quantities */
    private function legacyDelivery(int $h, int $c, int $s, array $quantities): void
    {
        $state = $this->reception($h, $c, 1000);
        $lines = [];
        foreach ($quantities as $i => $quantity) {
            $invoice = $this->invoice($s, $i === 0 ? 'delivered' : 'pending');
            $item = $this->item($invoice, $h, $quantity, $i === 0 ? 'delivered' : 'pending');
            $this->reserve($state, $h, $c, $s, $item, $quantity);
            $lines[] = [$item, $invoice, $quantity];
        }
        [$item, $invoice, $quantity] = $lines[0];
        $this->ledger($state, $h, null, null, null, 'sale', ['rs' => -$quantity, 'sd' => $quantity], "Entregado en factura #{$invoice}", (string) $invoice);
        $remaining = 1000;
        if ($state['rs'] >= $quantity) {
            $this->sale($state, $h, $c, $s, $item, $invoice, $quantity);
            $this->exit($h, $c, $quantity);
            $remaining = 1000 - $quantity;
        }
        $this->state($h, $c, $remaining);
    }

    /** @return array{h: int, c: int, s: int} */
    private function harvest(int $weight, ?int $sharedContainer = null): array
    {
        $h = ++$this->harvestId;
        $c = $sharedContainer ?? ++$this->containerId;
        $s = 1 + ($h % 7);
        $sharedContainer !== null || $this->containers[$c] = 0;
        $this->add('harvests', ['id' => $h, 'winery_id' => 500 + ($h % $this->wineries), 'container_id' => $c, 'harvest_start_date' => '2025-09-01', 'total_weight' => $weight,
            'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->rows['harvests']++;

        return [$h, $c, $s];
    }

    private function invoice(int $seller, string $delivery, string $status = 'draft'): int
    {
        $id = ++$this->invoiceId;
        $date = date('Y-m-d H:i:s', strtotime('2025-09-01 08:00:00') + mt_rand(0, 400) * 86400);
        $this->add('invoices', ['id' => $id, 'user_id' => $seller, 'invoice_type' => 'harvest_sale', 'invoice_number' => 'F'.$id, 'status' => $status,
            'payment_status' => 'unpaid', 'delivery_status' => $delivery, 'created_at' => $date, 'updated_at' => $date]);
        $this->rows['invoices']++;

        return $id;
    }

    private function item(int $invoice, int $harvest, int $quantity, string $delivery): int
    {
        $id = ++$this->itemId;
        $this->add('invoice_items', ['id' => $id, 'invoice_id' => $invoice, 'harvest_id' => $harvest, 'name' => 'Uva', 'quantity' => $quantity, 'unit_price' => 1,
            'subtotal' => $quantity, 'total' => $quantity, 'delivery_status' => $delivery, 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->rows['items']++;

        return $id;
    }

    /** @return array{after: int, av: int, rs: int, sd: int} */
    private function reception(int $h, int $c, int $weight): array
    {
        $state = ['after' => 0, 'av' => 0, 'rs' => 0, 'sd' => 0];
        $this->ledger($state, $h, $c, null, null, 'initial', ['change' => $weight, 'av' => $weight]);
        $this->add('container_histories', ['container_id' => $c, 'harvest_id' => $h, 'operation_type' => 'fill', 'quantity' => $weight,
            'start_date' => $this->stamp(), 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->rows['histories']++;

        return $state;
    }

    private function reserve(array &$state, int $h, int $c, int $s, int $item, int $quantity): void
    {
        $this->ledger($state, $h, $c, $s, $item, 'reserve', ['av' => -$quantity, 'rs' => $quantity]);
    }

    private function sale(array &$state, int $h, int $c, int $s, int $item, int $invoice, int $quantity): void
    {
        $this->ledger($state, $h, $c, $s, $item, 'sale', ['rs' => -$quantity, 'sd' => $quantity], "Venta confirmada - Factura #F{$invoice} aprobada", 'F'.$invoice);
    }

    private function exit(int $h, int $c, int $quantity): void
    {
        $this->add('container_histories', ['container_id' => $c, 'harvest_id' => $h, 'operation_type' => 'sale', 'quantity' => -$quantity,
            'start_date' => $this->stamp(), 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->rows['histories']++;
    }

    private function state(int $h, int $c, int $quantity): void
    {
        $this->add('container_current_states', ['container_id' => $c, 'harvest_id' => $h, 'current_quantity' => $quantity, 'available_qty' => 0, 'reserved_qty' => 0,
            'sold_qty' => 0, 'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->containers[$c] += $quantity;
        $this->rows['states']++;
    }

    /** @param array{after: int, av: int, rs: int, sd: int} $state @param array<string, int> $delta */
    private function ledger(array &$state, int $h, ?int $c, ?int $user, ?int $item, string $type, array $delta, ?string $notes = null, ?string $reference = null): void
    {
        $state['after'] += $delta['change'] ?? 0;
        $state['av'] += $delta['av'] ?? 0;
        $state['rs'] += $delta['rs'] ?? 0;
        $state['sd'] += $delta['sd'] ?? 0;
        $this->add('harvest_stocks', ['harvest_id' => $h, 'container_id' => $c, 'user_id' => $user, 'invoice_item_id' => $item, 'movement_type' => $type,
            'quantity_change' => $delta['change'] ?? 0, 'quantity_after' => $state['after'], 'available_qty' => $state['av'], 'reserved_qty' => $state['rs'],
            'sold_qty' => $state['sd'], 'gifted_qty' => 0, 'lost_qty' => 0, 'notes' => $notes, 'reference_number' => $reference,
            'created_at' => $this->stamp(), 'updated_at' => $this->stamp()]);
        $this->rows['ledger']++;
    }

    /** @param array<string, mixed> $row */
    private function add(string $table, array $row): void
    {
        $this->buffer[$table][] = $row;
        if (count($this->buffer[$table]) >= 1000 && $table !== 'harvests') {
            $this->db->table($table)->insert($this->buffer[$table]);
            $this->buffer[$table] = [];
        }
    }

    private function flush(): void
    {
        foreach ($this->containers as $id => $used) {
            $this->buffer['containers'][] = ['id' => $id, 'user_id' => 500, 'name' => 'Depósito '.$id, 'capacity' => 100000, 'used_capacity' => $used,
                'created_at' => $this->stamp(), 'updated_at' => $this->stamp()];
        }
        $this->rows['containers'] = count($this->containers);
        foreach (['containers', 'harvests', 'invoices', 'invoice_items', 'harvest_stocks', 'container_histories', 'container_current_states'] as $table) {
            foreach (array_chunk($this->buffer[$table] ?? [], 1000) as $chunk) {
                $this->db->table($table)->insert($chunk);
            }
            $this->buffer[$table] = [];
        }
    }

    private function stamp(): string
    {
        return date('Y-m-d H:i:s', strtotime('2025-09-01 00:00:00') + (++$this->tick));
    }
}
