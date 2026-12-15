<?php

namespace Tests\Concurrency;

use App\Models\ContainerCurrentState;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class InventoryRaceTest extends ConcurrencyTestCase
{
    private const HARVEST_LOCKED = 'from `harvests`.*for update';

    private const FIRST_LINE_MOVED = 'insert into `container_histories`';

    private const LINES_READ = 'from `invoice_items`';

    /** @return array<string, array{string, bool}> */
    public static function deliveries(): array
    {
        return [
            'observer, invoice first' => ['deliver', true],
            'observer, transfer first' => ['deliver', false],
            'sale screen, invoice first' => ['screen_deliver', true],
            'sale screen, transfer first' => ['screen_deliver', false],
        ];
    }

    /** @return array<string, array{int, int}> */
    public static function moveOrders(): array
    {
        return ['invoice first' => [0, 0], 'transfer first' => [500, 0]];
    }

    public function test_01_independent_transfers(): void
    {
        [$one, $two, $three, $four] = [$this->tank(), $this->tank(), $this->tank(), $this->tank()];
        [$a, $b] = [$this->harvestIn($one), $this->harvestIn($two)];

        $this->assertBothSucceed($this->race($this->move($a, $three), $this->move($b, $four)));

        $this->assertHarvest($a, $three, 1000);
        $this->assertHarvest($b, $four, 1000);
    }

    public function test_02_opposite_transfers(): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        [$a, $b] = [$this->harvestIn($one), $this->harvestIn($two)];

        $this->assertBothSucceed($this->race($this->move($a, $two), $this->move($b, $one)));

        $this->assertHarvest($a, $two, 1000);
        $this->assertHarvest($b, $one, 1000);
        $this->assertUsed(1000, $one);
        $this->assertUsed(1000, $two);
    }

    public function test_03_two_harvests_leave_one_container(): void
    {
        [$shared, $two, $three] = [$this->tank(), $this->tank(), $this->tank()];
        [$a, $b] = [$this->harvestIn($shared), $this->harvestIn($shared)];

        $this->assertBothSucceed($this->race($this->move($a, $two), $this->move($b, $three)));

        $this->assertHarvest($a, $two, 1000);
        $this->assertHarvest($b, $three, 1000);
        $this->assertUsed(0, $shared);
    }

    public function test_04_two_transfers_into_one_container(): void
    {
        [$one, $two, $shared] = [$this->tank(), $this->tank(), $this->tank()];
        [$a, $b] = [$this->harvestIn($one), $this->harvestIn($two)];

        $this->assertBothSucceed($this->race($this->move($a, $shared), $this->move($b, $shared)));

        $this->assertUsed(2000, $shared);
        $this->assertHarvest($a, $shared, 1000);
        $this->assertHarvest($b, $shared, 1000);
    }

    public function test_04b_two_receptions_into_one_container(): void
    {
        $tank = $this->tank();
        $template = $this->harvestIn(null);
        $attributes = array_merge($template->only(['winery_id', 'batch_id', 'plot_planting_id', 'vintage']), [
            'total_weight' => 500, 'harvest_start_date' => '2024-09-15', 'status' => 'active', 'container_id' => $tank->id,
        ]);
        $receive = ['action' => 'receive', 'attributes' => $attributes, 'barrier' => 'insert into `harvests`'];

        $this->assertBothSucceed($this->race($receive, $receive));

        $this->assertUsed(1000, $tank);
    }

    #[DataProvider('moveOrders')]
    public function test_05_direct_sale_and_transfer(int $delay): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        $a = $this->harvestIn($one);
        $invoice = $this->invoice([]);
        $invoice->updateQuietly(['delivery_status' => 'delivered']);

        $this->assertBothSucceed($this->race($this->addLine($invoice, $a, 400, $delay), $this->move($a, $two)));

        $this->assertHarvest($a, $two, 600, sold: 400);
        $this->assertUsed(0, $one);
        $this->assertUsed(600, $two);
    }

    #[DataProvider('moveOrders')]
    public function test_06_reservation_and_transfer(int $delay): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        $a = $this->harvestIn($one);
        $invoice = $this->invoice([]);

        $this->assertBothSucceed($this->race($this->addLine($invoice, $a, 400, $delay), $this->move($a, $two)));

        $this->assertHarvest($a, $two, 1000, reserved: 400);
        $this->assertUsed(1000, $two);
    }

    public function test_07_two_reservations_create_the_missing_state(): void
    {
        $tank = $this->tank();
        $a = $this->harvestIn($tank);
        ContainerCurrentState::where('harvest_id', $a->id)->delete();
        [$first, $second] = [$this->invoice([]), $this->invoice([])];

        $this->assertBothSucceed($this->race($this->addLine($first, $a, 100), $this->addLine($second, $a, 200)));

        $this->assertSame(1, ContainerCurrentState::where('harvest_id', $a->id)->count());
        $this->assertHarvest($a, $tank, 1000, reserved: 300);
    }

    #[DataProvider('moveOrders')]
    public function test_08_line_removal_and_transfer(int $delay): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        $a = $this->harvestIn($one);
        $invoice = $this->invoice([[$a, 400]]);
        $remove = ['action' => 'delete_line', 'invoice' => $invoice->id, 'harvest' => $a->id, 'barrier' => self::LINES_READ, 'delay' => $delay];

        $this->assertBothSucceed($this->race($remove, $this->move($a, $two)));

        $this->assertHarvest($a, $two, 1000);
        $this->assertSame(0, InvoiceItem::where('invoice_id', $invoice->id)->count());
    }

    public function test_22b_line_removal_that_read_before_a_transfer_keeps_the_reservation(): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        $a = $this->harvestIn($one);
        $invoice = $this->invoice([[$a, 400]]);

        $results = $this->race(
            ['action' => 'delete_line_after_read', 'invoice' => $invoice->id, 'harvest' => $a->id, 'barrier' => self::LINES_READ, 'delay' => 700],
            $this->move($a, $two),
        );

        $this->assertSame(['stale', 'ok'], $results);
        $this->assertSame(1, InvoiceItem::where('invoice_id', $invoice->id)->count());
        $this->assertHarvest($a, $two, 1000, reserved: 400);
    }

    #[DataProvider('deliveries')]
    public function test_09_delivery_of_two_harvests(string $action, bool $invoiceFirst): void
    {
        $this->assertDeliveryBesideTransfer($action, $invoiceFirst, lines: [0, 1], moved: 1);
    }

    #[DataProvider('deliveries')]
    public function test_10_delivery_of_three_harvests(string $action, bool $invoiceFirst): void
    {
        $this->assertDeliveryBesideTransfer($action, $invoiceFirst, lines: [0, 1, 2], moved: 2);
    }

    #[DataProvider('deliveries')]
    public function test_11_lines_in_reverse_harvest_order(string $action, bool $invoiceFirst): void
    {
        $this->assertDeliveryBesideTransfer($action, $invoiceFirst, lines: [1, 0], moved: 0);
    }

    #[DataProvider('deliveries')]
    public function test_12_repeated_harvest_lines(string $action, bool $invoiceFirst): void
    {
        $this->assertDeliveryBesideTransfer($action, $invoiceFirst, lines: [0, 1, 0], moved: 1);
    }

    public function test_13_two_deliveries_sharing_harvests(): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        [$a, $b] = [$this->harvestIn($one), $this->harvestIn($two)];
        $first = $this->invoice([[$a, 100], [$b, 100]]);
        $second = $this->invoice([[$b, 100], [$a, 100]]);

        $this->assertBothSucceed($this->race(
            ['action' => 'deliver', 'invoice' => $first->id, 'barrier' => self::FIRST_LINE_MOVED],
            ['action' => 'deliver', 'invoice' => $second->id, 'barrier' => self::FIRST_LINE_MOVED],
        ));

        $this->assertHarvest($a, $one, 800, sold: 200);
        $this->assertHarvest($b, $two, 800, sold: 200);
    }

    public function test_14_delivery_across_containers_and_unrelated_transfer(): void
    {
        [$one, $two, $three] = [$this->tank(), $this->tank(), $this->tank()];
        [$a, $b, $c] = [$this->harvestIn($one), $this->harvestIn($two), $this->harvestIn($three)];
        $invoice = $this->invoice([[$a, 100], [$b, 100]]);

        $this->assertBothSucceed($this->race(
            ['action' => 'deliver', 'invoice' => $invoice->id, 'barrier' => self::FIRST_LINE_MOVED],
            $this->move($c, $one),
        ));

        $this->assertHarvest($c, $one, 1000);
        $this->assertUsed(1900, $one);
        $this->assertUsed(900, $two);
    }

    #[DataProvider('moveOrders')]
    public function test_16_sale_cancellation_and_transfer(int $delay): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        [$a, $b] = [$this->harvestIn($one), $this->harvestIn($two)];
        $invoice = $this->invoice([[$a, 100], [$b, 100]], ['invoice_type' => 'harvest_sale']);
        $cancel = ['action' => 'screen_cancel', 'invoice' => $invoice->id, 'barrier' => self::LINES_READ, 'delay' => $delay];

        $this->assertBothSucceed($this->race($cancel, $this->move($b, $one)));

        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertHarvest($a, $one, 1000);
        $this->assertHarvest($b, $one, 1000);
        $this->assertUsed(2000, $one);
    }

    public function test_26_activity_deletion_after_invoicing_keeps_the_harvest(): void
    {
        $tank = $this->tank();
        [$harvest, $activity] = $this->harvestWithActivity($tank);
        $invoice = $this->invoice([]);

        // The deletion waits before locking until the invoice holds the harvest and has inserted its line.
        $deletion = array_merge($this->deleteActivity($activity), ['barrier' => 'from `agricultural_activities`']);

        $this->assertBothSucceed($this->race($this->addLine($invoice, $harvest, 400), $deletion));

        $this->assertNotNull($harvest->fresh(), 'The harvest of an invoiced activity was deleted.');
        $this->assertNull($harvest->fresh()->activity_id);
        $this->assertSame(1, InvoiceItem::where('invoice_id', $invoice->id)->where('harvest_id', $harvest->id)->count());
        $this->assertHarvest($harvest, $tank, 1000, reserved: 400);
        $this->assertUsed(1000, $tank);
    }

    public function test_27_invoicing_after_activity_deletion_is_rejected_without_partial_writes(): void
    {
        $tank = $this->tank();
        [$harvest, $activity] = $this->harvestWithActivity($tank);
        $invoice = $this->invoice([]);

        // The invoice reaches its own lock while the deletion holds the harvest, then asks for the harvest.
        $sale = array_merge($this->addLine($invoice, $harvest, 400), ['barrier' => 'from `invoices`.*for update']);

        $results = $this->race($this->deleteActivity($activity), $sale);

        $this->assertSame(['ok', 'stale'], $results, 'The invoice must be rejected as stale, not fail on a foreign key.');
        $this->assertNull(Harvest::find($harvest->id));
        $this->assertSame(0, InvoiceItem::where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, DB::table('harvest_stocks')->where('harvest_id', $harvest->id)->where('movement_type', 'reserve')->count());
        $this->assertUsed(0, $tank);
    }

    #[DataProvider('moveOrders')]
    public function test_17_status_cancellation_and_transfer(int $delay): void
    {
        $this->assertReleaseBesideTransfer('cancel', $delay);
    }

    #[DataProvider('moveOrders')]
    public function test_18_deletion_and_transfer(int $delay): void
    {
        $this->assertReleaseBesideTransfer('delete', $delay);
    }

    public function test_19_direct_sale_and_delivery(): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        [$a, $b] = [$this->harvestIn($one), $this->harvestIn($two)];
        $pending = $this->invoice([[$a, 100], [$b, 100]]);
        $delivered = $this->invoice([]);
        $delivered->updateQuietly(['delivery_status' => 'delivered']);

        $this->assertBothSucceed($this->race(
            ['action' => 'deliver', 'invoice' => $pending->id, 'barrier' => self::FIRST_LINE_MOVED],
            $this->addLine($delivered, $b, 50),
        ));

        $this->assertHarvest($b, $two, 850, sold: 150);
    }

    public function test_20_real_deadlock_reverts_the_outer_transaction(): void
    {
        $tank = $this->tank();
        $a = $this->harvestIn($tank);
        $invoice = $this->invoice([[$a, 400]]);
        // Row updates on these make the peer the heavier transaction, so InnoDB rolls back the delivery.
        $ballast = array_map(fn () => $this->tank(1)->id, range(1, 40));
        $before = $this->inventorySnapshot($invoice, $a, $tank);

        $results = $this->race(
            ['action' => 'deliver_after_read', 'invoice' => $invoice->id, 'barrier' => self::HARVEST_LOCKED],
            ['action' => 'opposite_order', 'harvest' => $a->id, 'to' => $tank->id, 'barrier' => 'from `containers`.*for update'],
        );

        $this->assertSame(['controlled-1213', 'ok'], $results);
        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertNull($invoice->fresh()->delivery_note_date);
        $this->assertSame($before, $this->inventorySnapshot($invoice, $a, $tank), 'The deadlock victim left a write behind.');
        $this->assertSame(['initial', 'reserve'], HarvestStock::where('harvest_id', $a->id)->orderBy('id')->pluck('movement_type')->all());
        $this->assertHarvest($a, $tank, 1000, reserved: 400);
        $this->assertUsed(1000, $tank);
        // The only committed writes are the winner's.
        $this->assertSame(40, DB::table('containers')->whereIn('id', $ballast)->where('used_capacity', 0.5)->count());
    }

    public function test_21_capacity_conflict_is_rejected_without_overfilling(): void
    {
        [$one, $two, $small] = [$this->tank(), $this->tank(), $this->tank(1500)];
        [$a, $b] = [$this->harvestIn($one), $this->harvestIn($two)];

        $results = $this->race($this->move($a, $small), $this->move($b, $small));

        $this->assertCount(1, array_keys($results, 'ok', true));
        $this->assertStringContainsString('HarvestStockException', implode(' ', $results));
        $this->assertUsed(1000, $small);
        $this->assertEquals(2000, $small->fresh()->used_capacity + $one->fresh()->used_capacity + $two->fresh()->used_capacity);
    }

    public function test_22_delivery_that_read_before_a_transfer_is_rejected_whole(): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        $a = $this->harvestIn($one);
        $invoice = $this->invoice([[$a, 400]]);

        $results = $this->race(
            ['action' => 'deliver_after_read', 'invoice' => $invoice->id, 'barrier' => self::LINES_READ, 'delay' => 700],
            $this->move($a, $two),
        );

        $this->assertSame(['stale', 'ok'], $results);
        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertHarvest($a, $two, 1000, reserved: 400);
    }

    /** @return array<string, array{int, int}> */
    public static function creationOrders(): array
    {
        return ['lines in harvest order' => [0, 1], 'lines in reverse order' => [1, 0]];
    }

    #[DataProvider('creationOrders')]
    public function test_24_multi_line_sale_creation_and_transfer(int $first, int $second): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_VITICULTURIST]);
        $tanks = [$this->tank(), $this->tank()];
        $harvests = [$this->ownedHarvest($seller, $tanks[0]), $this->ownedHarvest($seller, $tanks[1])];

        $results = $this->race(
            [
                'action' => 'create_sale',
                'user' => $seller->id,
                'lines' => [[$harvests[$first]->id, 100], [$harvests[$second]->id, 100]],
                'barrier' => 'insert into `harvest_stocks`',
            ],
            $this->move($harvests[$second], $tanks[$first]),
        );

        $this->assertBothSucceed($results);
        $this->assertSame(1, Invoice::where('user_id', $seller->id)->count());
        $this->assertHarvest($harvests[$second], $tanks[$first], 1000, reserved: 100);
        $this->assertHarvest($harvests[$first], $tanks[$first], 1000, reserved: 100);
    }

    /** @return array<string, array{string}> */
    public static function repeatedReleases(): array
    {
        return ['cancel' => ['cancel'], 'delete' => ['delete'], 'line removal' => ['delete_line'], 'delivery' => ['deliver']];
    }

    #[DataProvider('repeatedReleases')]
    public function test_25_the_same_operation_sent_twice_moves_the_stock_once(string $action): void
    {
        $tank = $this->tank();
        $harvest = $this->harvestIn($tank);
        $target = $this->invoice([[$harvest, 400]]);
        $this->invoice([[$harvest, 300]]);
        $request = ['action' => $action, 'invoice' => $target->id, 'harvest' => $harvest->id, 'barrier' => self::LINES_READ];

        $results = $this->race($request, $request);

        $this->assertContains('ok', $results);
        $action === 'deliver'
            ? $this->assertHarvest($harvest, $tank, 600, reserved: 300, sold: 400)
            : $this->assertHarvest($harvest, $tank, 1000, reserved: 300);
    }

    /**
     * Every row the losing delivery could write; the ledger and histories are taken whole, so a
     * write attributed to the wrong harvest is caught too.
     *
     * @param mixed $tank
     *
     * @return array<string, string>
     */
    private function inventorySnapshot(Invoice $invoice, Harvest $harvest, $tank): array
    {
        $rows = fn (string $table, ?array $where = null) => DB::table($table)
            ->when($where, fn ($query) => $query->where(...$where))
            ->orderBy('id')->get()->toJson();

        return [
            'invoice' => $rows('invoices', ['id', $invoice->id]),
            'lines' => $rows('invoice_items', ['invoice_id', $invoice->id]),
            'harvest' => $rows('harvests', ['id', $harvest->id]),
            'container' => $rows('containers', ['id', $tank->id]),
            'states' => $rows('container_current_states'),
            'ledger' => $rows('harvest_stocks'),
            'histories' => $rows('container_histories'),
        ];
    }

    private function ownedHarvest(User $seller, $tank): Harvest
    {
        $harvest = $this->harvestIn($tank);
        $activity = \App\Models\AgriculturalActivity::factory()->create(['viticulturist_id' => $seller->id]);
        $harvest->forceFill(['activity_id' => $activity->id])->saveQuietly();

        return $harvest;
    }

    /** @return array{Harvest, \App\Models\AgriculturalActivity} */
    private function harvestWithActivity($tank): array
    {
        $harvest = $this->harvestIn($tank);
        $activity = \App\Models\AgriculturalActivity::factory()->create(['viticulturist_id' => $this->viticulturist->id]);
        $harvest->forceFill(['activity_id' => $activity->id])->saveQuietly();

        return [$harvest, $activity];
    }

    private function deleteActivity(\App\Models\AgriculturalActivity $activity): array
    {
        return ['action' => 'delete_activity', 'activity' => $activity->id, 'barrier' => self::HARVEST_LOCKED];
    }

    private function move(Harvest $harvest, $tank): array
    {
        return ['action' => 'move', 'harvest' => $harvest->id, 'to' => $tank->id, 'barrier' => self::HARVEST_LOCKED];
    }

    private function addLine(Invoice $invoice, Harvest $harvest, int $quantity, int $delay = 0): array
    {
        return [
            'action' => 'add_line', 'invoice' => $invoice->id, 'harvest' => $harvest->id, 'quantity' => $quantity,
            'barrier' => 'insert into `invoice_items`', 'delay' => $delay,
        ];
    }

    private function assertBothSucceed(array $results): void
    {
        $this->assertSame(['ok', 'ok'], $results, 'Both legitimate operations must finish.');
    }

    private function assertDeliveryBesideTransfer(string $action, bool $invoiceFirst, array $lines, int $moved): void
    {
        $count = count(array_unique($lines));
        $tanks = array_map(fn () => $this->tank(), range(1, $count));
        $harvests = array_map(fn ($tank) => $this->harvestIn($tank), $tanks);
        $target = $this->tank();
        $invoice = $this->invoice(array_map(fn (int $i) => [$harvests[$i], 100], $lines), ['invoice_type' => 'harvest_sale']);

        $this->assertBothSucceed($this->race(
            [
                'action' => $action,
                'invoice' => $invoice->id,
                'barrier' => $invoiceFirst ? self::FIRST_LINE_MOVED : self::LINES_READ,
                'delay' => $invoiceFirst ? 0 : 500,
            ],
            $this->move($harvests[$moved], $target),
        ));

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        foreach ($harvests as $i => $harvest) {
            $sold = 100 * count(array_keys($lines, $i, true));
            $tank = $i === $moved ? $target : $tanks[$i];
            $this->assertHarvest($harvest, $tank, 1000 - $sold, sold: $sold);
            $this->assertUsed(1000 - $sold, $tank);
        }
    }

    private function assertReleaseBesideTransfer(string $action, int $delay): void
    {
        [$one, $two] = [$this->tank(), $this->tank()];
        [$a, $b] = [$this->harvestIn($one), $this->harvestIn($two)];
        $invoice = $this->invoice([[$a, 100], [$b, 100]]);
        $release = ['action' => $action, 'invoice' => $invoice->id, 'barrier' => self::LINES_READ, 'delay' => $delay];

        $this->assertBothSucceed($this->race($release, $this->move($b, $one)));

        $this->assertHarvest($a, $one, 1000);
        $this->assertHarvest($b, $one, 1000);
    }
}
