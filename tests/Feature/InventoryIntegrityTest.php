<?php

namespace Tests\Feature;

use App\Exceptions\StockConcurrencyException;
use App\Livewire\Viticulturist\Invoices\Index as InvoiceList;
use App\Livewire\Winery\Harvest\Reception\Assign;
use App\Livewire\Winery\Harvest\Reception\Index as ReceptionList;
use App\Models\AgriculturalActivity;
use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\MarketedHarvest;
use App\Models\User;
use App\Services\ContainerStockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Traits\CreatesDeliveryScenario;

class InventoryIntegrityTest extends WineryTestCase
{
    use CreatesDeliveryScenario;

    private Container $tank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpScenario();
        $this->actingAs($this->winery);
        $this->tank = $this->makeContainer();
    }

    public function test_deleting_a_delivered_draft_returns_the_grapes_to_the_tank(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->invoice($harvest, 400);
        $invoice->update(['delivery_status' => 'delivered']);
        $this->assertPhysical($harvest, 600);

        $invoice->delete();

        $this->assertPhysical($harvest, 1000);
        $this->assertLedger($harvest, available: 1000, reserved: 0, sold: 0);
    }

    public function test_an_already_cancelled_delivery_is_not_released_twice(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->invoice($harvest, 400);
        $this->invoice($harvest, 300);
        $invoice->update(['delivery_status' => 'cancelled']);

        $invoice->items()->get()->each->delete();
        $invoice->delete();

        $this->assertLedger($harvest, available: 700, reserved: 300, sold: 0);
    }

    public function test_releasing_or_confirming_the_same_line_twice_moves_it_once(): void
    {
        $harvest = $this->harvest();
        $line = $this->invoice($harvest, 400)->items()->sole();
        $this->invoice($harvest, 500);
        $stock = app(ContainerStockService::class);

        $stock->confirmSale($harvest, $line);
        $stock->confirmSale($harvest, $line);
        $this->assertLedger($harvest, available: 100, reserved: 500, sold: 400);

        $stock->releaseFromInvoice($harvest, $line, 'sent');
        $stock->releaseFromInvoice($harvest, $line, 'sent');
        $stock->unreserveStock($harvest, $line);
        $this->assertLedger($harvest, available: 500, reserved: 500, sold: 0);
    }

    public function test_a_line_whose_release_fails_is_not_removed(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->invoice($harvest, 400);
        $this->failOn('insert into `harvest_stocks`');

        try {
            DB::transaction(fn () => $invoice->items()->get()->each->delete());
            $this->fail('The removal should not succeed.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, InvoiceItem::where('invoice_id', $invoice->id)->count());
        $this->assertLedger($harvest, available: 600, reserved: 400, sold: 0);
    }

    public function test_a_failed_cancellation_from_the_list_changes_nothing_and_hides_sql(): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_VITICULTURIST]);
        $harvest = $this->harvest();
        $invoice = $this->invoice($harvest, 400, ['user_id' => $seller->id]);
        $this->actingAs($seller);
        $this->failOn('insert into `harvest_stocks`');

        $component = Livewire::test(InvoiceList::class)->call('cancel', $invoice->id);

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertLedger($harvest, available: 600, reserved: 400, sold: 0);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($component->effects));
    }

    public function test_deleting_a_grape_settlement_through_the_api_releases_its_reservation(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->invoice($harvest, 400, ['invoice_type' => 'grape_purchase']);
        Sanctum::actingAs($this->winery, ['*']);

        $this->deleteJson("/api/v1/winery/grape-invoices/{$invoice->id}")->assertOk();

        $this->assertLedger($harvest, available: 1000, reserved: 0, sold: 0);
    }

    public function test_a_stock_conflict_answers_409_without_sql(): void
    {
        $harvest = $this->harvest();
        $invoice = $this->invoice($harvest, 400, ['invoice_type' => 'grape_purchase']);
        Sanctum::actingAs($this->winery, ['*']);
        $this->failOn('insert into `harvest_stocks`', new StockConcurrencyException);

        $response = $this->deleteJson("/api/v1/winery/grape-invoices/{$invoice->id}")->assertStatus(409);

        $this->assertStringNotContainsString('insert', (string) $response->getContent());
        $this->assertNotNull(Invoice::find($invoice->id));
    }

    public function test_removing_a_partly_sold_reception_frees_only_what_is_left(): void
    {
        [$sold, $neighbour] = [$this->harvest(), $this->harvest()];
        $this->invoice($sold, 400)->update(['delivery_status' => 'delivered']);
        $this->assertEquals(1600, $this->tank->fresh()->used_capacity);

        $sold->delete();

        $this->assertEquals(1000, $this->tank->fresh()->used_capacity);
        $this->assertPhysical($neighbour, 1000);
    }

    public function test_a_cancelled_reception_frees_its_capacity_once(): void
    {
        [$cancelled, $neighbour] = [$this->harvest(), $this->harvest()];
        Livewire::test(ReceptionList::class)->call('cancelReception', $cancelled->id);
        $this->assertEquals(1000, $this->tank->fresh()->used_capacity);

        $cancelled->fresh()->delete();

        $this->assertEquals(1000, $this->tank->fresh()->used_capacity);
        $this->assertPhysical($neighbour, 1000);
    }

    public function test_assignment_checks_capacity_against_what_is_physically_left(): void
    {
        $harvest = $this->harvest();
        $this->invoice($harvest, 400)->update(['delivery_status' => 'delivered']);
        $small = $this->makeContainer(['capacity' => 700]);

        Livewire::test(Assign::class, ['harvest' => $harvest->fresh()])
            ->set('container_id', (string) $small->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals(600, $small->fresh()->used_capacity);
        $this->assertEquals(0, $this->tank->fresh()->used_capacity);
    }

    public function test_the_api_does_not_reweigh_a_cancelled_reception(): void
    {
        $harvest = $this->harvest();
        Livewire::test(ReceptionList::class)->call('cancelReception', $harvest->id);
        Sanctum::actingAs($this->winery, ['*']);

        $this->putJson("/api/v1/winery/grape-receptions/{$harvest->id}", ['total_weight' => 1100])->assertStatus(422);

        $this->assertEquals(0, $this->tank->fresh()->used_capacity);
    }

    public function test_the_api_does_not_reweigh_a_settled_reception(): void
    {
        $harvest = $this->harvest();
        $this->invoice($harvest, 400, ['invoice_type' => 'grape_purchase']);
        Sanctum::actingAs($this->winery, ['*']);

        $this->putJson("/api/v1/winery/grape-receptions/{$harvest->id}", ['total_weight' => 1100])->assertStatus(422);
        $this->putJson("/api/v1/winery/grape-receptions/{$harvest->id}", ['notes' => 'ok'])->assertOk();

        $this->assertEquals(1000, $harvest->fresh()->total_weight);
    }

    public function test_deleting_a_harvest_activity_frees_its_container(): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_VITICULTURIST]);
        $activity = AgriculturalActivity::factory()->create(['viticulturist_id' => $seller->id]);
        $harvest = $this->harvest(['activity_id' => $activity->id]);

        $activity->delete();

        $this->assertNull(Harvest::find($harvest->id));
        $this->assertEquals(0, $this->tank->fresh()->used_capacity);
    }

    /** @return array<string, array{string}> */
    public static function harvestRecords(): array
    {
        return array_map(fn (string $kind) => [$kind], [
            'pending invoice line' => 'reserved', 'delivered invoice line' => 'sold', 'stock movement without invoice' => 'gift',
            'removed invoice line' => 'removed', 'promoted reception' => 'reception', 'marketed delivery' => 'marketed', 'wine batch' => 'wine',
        ]);
    }

    #[DataProvider('harvestRecords')]
    public function test_deleting_a_harvest_activity_keeps_a_harvest_that_has_records(string $record): void
    {
        $seller = User::factory()->create(['role' => User::ROLE_VITICULTURIST]);
        $activity = AgriculturalActivity::factory()->create(['viticulturist_id' => $seller->id]);
        $harvest = $this->harvest(['activity_id' => $activity->id]);
        $this->addRecord($record, $harvest);
        $before = $this->recordsOf($harvest);

        $activity->delete();

        $this->assertModelMissing($activity);
        $this->assertNull($harvest->fresh()->activity_id);
        $this->assertSame($before, $this->recordsOf($harvest));
    }

    private function addRecord(string $record, Harvest $harvest): void
    {
        match ($record) {
            'reserved' => $this->invoice($harvest, 400),
            'sold' => $this->invoice($harvest, 400)->update(['delivery_status' => 'delivered']),
            'removed' => InvoiceItem::withoutEvents(fn () => InvoiceItem::factory()->create(['harvest_id' => $harvest->id, 'quantity' => 100, 'deleted_at' => now()])),
            'gift' => HarvestStock::create([
                'harvest_id' => $harvest->id, 'user_id' => $this->winery->id, 'movement_type' => 'gift', 'quantity_change' => -10,
                'quantity_after' => 990, 'available_qty' => 990, 'reserved_qty' => 0, 'sold_qty' => 0, 'gifted_qty' => 10, 'lost_qty' => 0,
            ]),
            'reception' => $this->makeWineryReception()->forceFill(['notebook_harvest_id' => $harvest->id])->saveQuietly(),
            'marketed' => MarketedHarvest::create([
                'harvest_id' => $harvest->id, 'campaign_id' => $harvest->batch->campaign_id, 'viticulturist_id' => $this->viticulturist->id,
                'delivery_date' => '2024-09-20', 'quantity_kg' => 100,
            ]),
            'wine' => Schema::withoutForeignKeyConstraints(fn () => DB::table('wine_harvests')->insert([
                'wine_id' => 999999, 'harvest_id' => $harvest->id, 'quantity_kg' => 100,
            ])),
        };
    }

    /** @return array<string, mixed> */
    private function recordsOf(Harvest $harvest): array
    {
        $count = fn (string $table, string $column = 'harvest_id') => DB::table($table)->where($column, $harvest->id)->count();

        return [
            'harvest' => $count('harvests', 'id'),
            'ledger' => $count('harvest_stocks'),
            'lines' => $count('invoice_items'),
            'receptions' => $count('harvests', 'notebook_harvest_id'),
            'marketed' => $count('marketed_harvests'),
            'wines' => $count('wine_harvests'),
            'used_capacity' => (float) $this->tank->fresh()->used_capacity,
        ];
    }

    private function harvest(array $attributes = []): Harvest
    {
        return $this->makeWineryReception($attributes + ['container_id' => $this->tank->id]);
    }

    private function invoice(Harvest $harvest, int $quantity, array $attributes = []): Invoice
    {
        $invoice = Invoice::factory()->create($attributes + [
            'user_id' => $this->winery->id,
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
        ]);
        InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'harvest_id' => $harvest->id, 'quantity' => $quantity]);

        return $invoice;
    }

    private function assertPhysical(Harvest $harvest, int $expected): void
    {
        $state = ContainerCurrentState::where('harvest_id', $harvest->id)->where('container_id', $this->tank->id)->firstOrFail();

        $this->assertEquals($expected, $state->current_quantity);
    }

    private function assertLedger(Harvest $harvest, int $available, int $reserved, int $sold): void
    {
        $ledger = HarvestStock::where('harvest_id', $harvest->id)->orderByDesc('id')->firstOrFail();

        $this->assertEquals(
            [$available, $reserved, $sold],
            [(float) $ledger->available_qty, (float) $ledger->reserved_qty, (float) $ledger->sold_qty]
        );
    }

    private function failOn(string $needle, ?\Throwable $error = null): void
    {
        DB::listen(function ($query) use ($needle, $error) {
            if (str_contains($query->sql, $needle)) {
                throw $error ?? new \RuntimeException('forced');
            }
        });
    }
}
