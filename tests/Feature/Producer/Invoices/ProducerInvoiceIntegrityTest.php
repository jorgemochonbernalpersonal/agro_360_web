<?php

namespace Tests\Feature\Producer\Invoices;

use App\Livewire\Producer\Invoices\Create;
use App\Livewire\Producer\Invoices\Edit;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\Client;
use App\Models\ClientAddress;
use App\Models\GrapeVariety;
use App\Models\Harvest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceStockMovement;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\ProductLot;
use App\Models\Tax;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\ProducerTestCase;

class ProducerInvoiceIntegrityTest extends ProducerTestCase
{
    private User $producer;

    private User $other;

    private Client $client;

    private ClientAddress $address;

    private Client $foreignClient;

    private ClientAddress $foreignAddress;

    private Tax $tax;

    private ProductLot $foreignLot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->producer = $this->makeProducer();
        $this->other = $this->makeOtherProducer();
        $this->actingAs($this->producer);

        [$this->client, $this->address] = $this->makeClientWithAddress($this->producer, 'Own');
        [$this->foreignClient, $this->foreignAddress] = $this->makeClientWithAddress($this->other, 'Foreign');

        $this->tax = Tax::create([
            'name' => 'IVA 10%',
            'code' => 'IVA',
            'rate' => 10,
            'active' => true,
            'is_default' => false,
        ]);
    }

    public function test_delivering_a_historical_invoice_with_a_foreign_lot_leaves_that_lot_untouched(): void
    {
        $invoice = $this->crossedInvoice();

        $this->changeDelivery($invoice, 'delivered');

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        $this->assertLot($this->foreignLot, available: 90, reserved: 10, sold: 5);
        $this->assertSame(0, InvoiceStockMovement::where('wine_lot_id', $this->foreignLot->id)->count());
    }

    public function test_cancelling_a_historical_invoice_with_a_foreign_lot_leaves_that_lot_untouched(): void
    {
        $invoice = $this->crossedInvoice();

        $this->changeDelivery($invoice, 'cancelled');

        $this->assertSame('cancelled', $invoice->fresh()->delivery_status);
        $this->assertLot($this->foreignLot, available: 90, reserved: 10, sold: 5);
        $this->assertSame(0, InvoiceStockMovement::where('wine_lot_id', $this->foreignLot->id)->count());
    }

    public function test_an_own_lot_with_a_non_wine_concept_is_rejected_without_side_effects(): void
    {
        $lot = $this->makeLot($this->producer, 'Own Lot');

        $this->submitCreate([array_merge($this->wineItem($lot->id, 5), ['concept_type' => 'other'])]);

        $this->assertSame(0, Invoice::where('user_id', $this->producer->id)->count());
        $this->assertLot($lot, available: 90, reserved: 10, sold: 5);
    }

    public function test_a_harvest_line_with_a_non_harvest_concept_is_rejected_without_side_effects(): void
    {
        $harvest = $this->makeHarvest($this->producer, 'Own Plot Name');

        $this->submitCreate([array_merge($this->harvestItem($harvest->id, 5), ['concept_type' => 'other'])]);

        $this->assertSame(0, Invoice::where('user_id', $this->producer->id)->count());
        $this->assertSame(0, InvoiceItem::where('harvest_id', $harvest->id)->count());
    }

    public function test_a_line_with_a_harvest_and_a_lot_is_rejected_without_side_effects(): void
    {
        $lot = $this->makeLot($this->producer, 'Own Lot');
        $harvest = $this->makeHarvest($this->producer, 'Own Plot Name');

        $this->submitCreate([array_merge($this->wineItem($lot->id, 5), ['harvest_id' => $harvest->id])]);

        $this->assertSame(0, Invoice::where('user_id', $this->producer->id)->count());
        $this->assertLot($lot, available: 90, reserved: 10, sold: 5);
    }

    public function test_an_address_of_another_own_client_is_rejected(): void
    {
        [, $otherAddress] = $this->makeClientWithAddress($this->producer, 'Second');

        $this->submitCreate([$this->serviceItem()], $this->client->id, $otherAddress->id)
            ->assertHasErrors(['client_address_id']);

        $this->assertSame(0, Invoice::where('user_id', $this->producer->id)->count());
    }

    public function test_updating_with_an_address_of_another_own_client_is_rejected(): void
    {
        [, $otherAddress] = $this->makeClientWithAddress($this->producer, 'Second');
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('client_address_id', (string) $otherAddress->id)
            ->call('update')
            ->assertHasErrors(['client_address_id']);

        $this->assertSame($this->address->id, $invoice->fresh()->client_address_id);
    }

    public function test_an_invoice_sent_for_issue_keeps_the_billing_data_of_its_own_address(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        $this->issue($invoice->fresh());

        $this->assertSame('sent', $invoice->fresh()->status);
        $this->assertSame('Own Street 1', $invoice->fresh()->billing_address);
    }

    public function test_billing_snapshot_ignores_an_address_that_does_not_belong_to_the_client(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);
        $invoice->updateQuietly(['client_address_id' => $this->foreignAddress->id]);

        $this->issue($invoice->fresh());

        $this->assertNotSame('Foreign Street 1', $invoice->fresh()->billing_address);
        $this->assertNotSame('foreign-address@example.test', $invoice->fresh()->billing_email);
    }

    public function test_a_rejected_update_rolls_back_items_and_stock_movements(): void
    {
        $lot = $this->makeLot($this->producer, 'Own Lot');
        $invoice = $this->createOwnInvoice([$this->wineItem($lot->id, 5)]);
        $movements = InvoiceStockMovement::count();

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('items', [array_merge($this->wineItem($lot->id, 3), ['concept_type' => 'other'])])
            ->call('update');

        $this->assertSame(1, $invoice->items()->count());
        $this->assertEquals(5, (float) $invoice->items()->first()->quantity);
        $this->assertSame($movements, InvoiceStockMovement::count());
        $this->assertLot($lot, available: 85, reserved: 15, sold: 5);
    }

    private function crossedInvoice(): Invoice
    {
        $this->foreignLot = $this->makeLot($this->other, 'Foreign Lot');
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        InvoiceItem::withoutEvents(fn () => $invoice->items()->create([
            'wine_lot_id' => $this->foreignLot->id,
            'concept_type' => 'wine',
            'name' => 'Historical crossed line',
            'quantity' => 5,
            'unit' => 'botella',
            'unit_price' => 10,
            'subtotal' => 50,
            'total' => 50,
        ]));

        return $invoice->fresh();
    }

    private function submitCreate(array $items, ?int $clientId = null, ?int $addressId = null): Testable
    {
        return Livewire::test(Create::class)
            ->set('client_id', (string) ($clientId ?? $this->client->id))
            ->set('client_address_id', (string) ($addressId ?? $this->address->id))
            ->set('invoice_date', now()->toDateString())
            ->set('delivery_note_date', now()->toDateString())
            ->set('items', $items)
            ->call('save');
    }

    private function createOwnInvoice(array $items): Invoice
    {
        $this->submitCreate($items)->assertHasNoErrors();

        $invoice = $this->latestOwnInvoice();
        $this->assertNotNull($invoice);

        return $invoice;
    }

    private function latestOwnInvoice(): ?Invoice
    {
        return Invoice::where('user_id', $this->producer->id)->latest('id')->first();
    }

    private function changeDelivery(Invoice $invoice, string $status): void
    {
        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('delivery_status', $status)
            ->call('saveStatuses')
            ->call('confirmDeliveryStatus');
    }

    private function issue(Invoice $invoice): void
    {
        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->call('openInvoiceModal')
            ->call('markAsSent')
            ->assertHasNoErrors();
    }

    private function assertLot(ProductLot $lot, int $available, int $reserved, int $sold): void
    {
        $fresh = $lot->fresh();

        $this->assertEquals(
            ['available' => $available, 'reserved' => $reserved, 'sold' => $sold],
            [
                'available' => (int) $fresh->available_quantity,
                'reserved' => (int) $fresh->reserved_quantity,
                'sold' => (int) $fresh->sold_quantity,
            ],
        );
    }

    private function makeClientWithAddress(User $owner, string $label): array
    {
        $slug = strtolower($label);

        $client = Client::create([
            'user_id' => $owner->id,
            'client_type' => 'company',
            'company_name' => "{$label} Synthetic Company",
            'email' => "{$slug}-client@example.test",
            'active' => true,
        ]);

        $address = ClientAddress::create([
            'client_id' => $client->id,
            'first_name' => "{$label} Contact",
            'email' => "{$slug}-address@example.test",
            'phone' => $owner->is($this->producer) ? '000000001' : '000000002',
            'address' => "{$label} Street 1",
            'is_default' => true,
        ]);

        return [$client, $address];
    }

    private function makeLot(User $owner, string $name): ProductLot
    {
        return ProductLot::create([
            'user_id' => $owner->id,
            'name' => $name,
            'available_quantity' => 90,
            'reserved_quantity' => 10,
            'sold_quantity' => 5,
            'unit' => 'botellas',
            'price_per_unit' => 8,
            'archived' => false,
        ]);
    }

    private function makeHarvest(User $owner, string $plotName): Harvest
    {
        $variety = GrapeVariety::firstOrCreate(['code' => 'TEMP'], ['name' => 'Tempranillo', 'color' => 'red']);

        $plot = Plot::create([
            'viticulturist_id' => $owner->id,
            'name' => $plotName,
            'reference' => 'REF-'.$owner->id,
            'area' => 2.0,
            'active' => true,
        ]);

        $planting = PlotPlanting::create([
            'plot_id' => $plot->id,
            'grape_variety_id' => $variety->id,
            'area_planted' => 2.0,
            'planting_year' => now()->year - 5,
            'status' => 'active',
        ]);

        $activity = AgriculturalActivity::create([
            'plot_id' => $plot->id,
            'viticulturist_id' => $owner->id,
            'campaign_id' => Campaign::getOrCreateActiveForYear($owner->id, now()->year)->id,
            'activity_type' => 'harvest',
            'activity_date' => now()->toDateString(),
        ]);

        return Harvest::withoutEvents(fn () => Harvest::create([
            'activity_id' => $activity->id,
            'plot_planting_id' => $planting->id,
            'harvest_start_date' => now()->toDateString(),
            'total_weight' => 500,
            'status' => 'active',
        ]));
    }

    private function serviceItem(): array
    {
        return $this->item(['concept_type' => 'service', 'name' => 'Synthetic service', 'quantity' => 1]);
    }

    private function wineItem(int $lotId, float $quantity): array
    {
        return $this->item(['wine_lot_id' => $lotId, 'concept_type' => 'wine', 'quantity' => $quantity]);
    }

    private function harvestItem(int $harvestId, float $quantity): array
    {
        return $this->item(['harvest_id' => $harvestId, 'concept_type' => 'harvest', 'quantity' => $quantity, 'unit' => 'kg']);
    }

    private function item(array $overrides): array
    {
        return array_merge([
            'id' => null,
            'harvest_id' => null,
            'wine_lot_id' => null,
            'concept_type' => 'other',
            'name' => 'Synthetic line',
            'description' => '',
            'sku' => '',
            'quantity' => 1,
            'unit' => 'unidades',
            'available_qty' => null,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'tax_id' => $this->tax->id,
        ], $overrides);
    }
}
