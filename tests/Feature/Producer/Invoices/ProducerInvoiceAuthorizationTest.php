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
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\ProductLot;
use App\Models\Tax;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\ProducerTestCase;

class ProducerInvoiceAuthorizationTest extends ProducerTestCase
{
    private User $producer;

    private User $other;

    private Client $client;

    private ClientAddress $address;

    private Client $foreignClient;

    private ClientAddress $foreignAddress;

    private Tax $tax;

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

    public function test_create_form_shows_addresses_of_an_own_client(): void
    {
        Livewire::test(Create::class)
            ->set('client_id', (string) $this->client->id)
            ->assertSet('client_address_id', (string) $this->address->id)
            ->assertSee('Own Street 1');
    }

    public function test_create_form_does_not_expose_addresses_of_a_foreign_client(): void
    {
        Livewire::test(Create::class)
            ->set('client_id', (string) $this->foreignClient->id)
            ->assertDontSee('Foreign Street 1')
            ->assertNotSet('client_address_id', (string) $this->foreignAddress->id);
    }

    public function test_edit_form_does_not_expose_addresses_of_a_foreign_client(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->assertSee('Own Street 1')
            ->set('client_id', (string) $this->foreignClient->id)
            ->assertDontSee('Foreign Street 1')
            ->assertNotSet('client_address_id', (string) $this->foreignAddress->id);
    }

    public function test_create_with_own_client_and_address_copies_own_billing_data(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        $this->assertSame('Own Street 1', $invoice->billing_address);
        $this->assertSame('own-address@example.test', $invoice->billing_email);
    }

    public function test_create_rejects_a_foreign_client(): void
    {
        $this->submitCreate([$this->serviceItem()], $this->foreignClient->id, $this->foreignAddress->id)
            ->assertHasErrors(['client_id']);

        $this->assertSame(0, Invoice::where('user_id', $this->producer->id)->count());
    }

    public function test_create_never_stores_a_foreign_address(): void
    {
        $this->submitCreate([$this->serviceItem()], $this->client->id, $this->foreignAddress->id);

        $this->assertNoForeignAddressData();
    }

    public function test_update_never_stores_a_foreign_address(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('client_address_id', (string) $this->foreignAddress->id)
            ->call('update');

        $this->assertNoForeignAddressData();
    }

    public function test_issuing_an_updated_draft_never_copies_foreign_billing_data(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('client_address_id', (string) $this->foreignAddress->id)
            ->call('update');

        $this->issue($invoice->fresh());

        $this->assertSame('sent', $invoice->fresh()->status);
        $this->assertNoForeignAddressData();
    }

    public function test_update_rejects_a_foreign_client(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('client_id', (string) $this->foreignClient->id)
            ->set('client_address_id', (string) $this->foreignAddress->id)
            ->call('update')
            ->assertHasErrors(['client_id']);

        $this->assertSame($this->client->id, $invoice->fresh()->client_id);
        $this->assertNoForeignAddressData();
    }

    public function test_edit_form_of_a_foreign_invoice_is_not_reachable(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        $this->actingAs($this->other)
            ->get(route('producer.invoices.mixed.edit', $invoice->id))
            ->assertNotFound();
    }

    public function test_pdf_documents_of_a_foreign_invoice_are_not_reachable(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        $this->actingAs($this->other);

        $this->get(route('producer.invoices.mixed.pdf', $invoice->id))->assertNotFound();
        $this->get(route('producer.invoices.mixed.delivery-note-pdf', $invoice->id))->assertNotFound();
    }

    public function test_an_own_harvest_can_be_added_to_the_form(): void
    {
        $harvest = $this->makeHarvest($this->producer, 'Own Plot Name');

        $items = Livewire::test(Create::class)
            ->set('selectedHarvestId', (string) $harvest->id)
            ->call('addHarvestToInvoice')
            ->get('items');

        $this->assertCount(1, $items);
    }

    public function test_a_foreign_harvest_cannot_be_loaded_into_the_form(): void
    {
        $harvest = $this->makeHarvest($this->other, 'Foreign Plot Name');

        $component = Livewire::test(Create::class)
            ->set('selectedHarvestId', (string) $harvest->id)
            ->call('addHarvestToInvoice');

        $items = json_encode($component->get('items'));
        $this->assertSame('[]', $items, 'Form state holds data of another producer: '.$items);
    }

    public function test_a_foreign_lot_cannot_be_loaded_into_the_form(): void
    {
        $lot = $this->makeLot($this->other, 'Foreign Lot Name');

        $component = Livewire::test(Create::class)
            ->set('selectedLotId', (string) $lot->id)
            ->call('addWineToInvoice');

        $items = json_encode($component->get('items'));
        $this->assertSame('[]', $items, 'Form state holds data of another producer: '.$items);
    }

    public function test_create_rejects_a_foreign_harvest_without_moving_its_stock(): void
    {
        $harvest = $this->makeHarvest($this->other, 'Foreign Plot Name');

        $this->submitCreate([$this->harvestItem($harvest->id, 50)]);

        $this->assertSame(0, Invoice::where('user_id', $this->producer->id)->count());
        $this->assertSame(0, InvoiceItem::where('harvest_id', $harvest->id)->count());
        $this->assertSame(0, HarvestStock::where('harvest_id', $harvest->id)->count());
    }

    public function test_update_rejects_a_foreign_harvest_and_keeps_the_document_and_stock(): void
    {
        $own = $this->makeLot($this->producer, 'Own Lot');
        $harvest = $this->makeHarvest($this->other, 'Foreign Plot Name');
        $invoice = $this->createOwnInvoice([$this->wineItem($own->id, 5)]);

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('items', [$this->harvestItem($harvest->id, 50)])
            ->call('update');

        $this->assertSame([$own->id], $invoice->items()->pluck('wine_lot_id')->all());
        $this->assertLot($own, available: 85, reserved: 15, sold: 5);
        $this->assertSame(0, HarvestStock::where('harvest_id', $harvest->id)->count());
    }

    public function test_an_own_lot_follows_the_delivery_lifecycle(): void
    {
        $lot = $this->makeLot($this->producer, 'Own Lot');
        $invoice = $this->createOwnInvoice([$this->wineItem($lot->id, 5)]);
        $this->assertLot($lot, available: 85, reserved: 15, sold: 5);

        $this->changeDelivery($invoice, 'delivered');

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        $this->assertLot($lot, available: 85, reserved: 10, sold: 10);
    }

    public function test_an_own_lot_is_restored_on_cancellation_and_edit(): void
    {
        $lot = $this->makeLot($this->producer, 'Own Lot');
        $invoice = $this->createOwnInvoice([$this->wineItem($lot->id, 5)]);

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('items', [$this->wineItem($lot->id, 2)])
            ->call('update')
            ->assertHasNoErrors();
        $this->assertLot($lot, available: 88, reserved: 12, sold: 5);

        $this->changeDelivery($invoice->fresh(), 'cancelled');
        $this->assertLot($lot, available: 90, reserved: 10, sold: 5);
    }

    public function test_create_never_references_a_foreign_lot(): void
    {
        $lot = $this->makeLot($this->other, 'Foreign Lot');

        $this->submitCreate([$this->wineItem($lot->id, 5)]);

        $this->assertSame(0, InvoiceItem::where('wine_lot_id', $lot->id)->count());
        $this->assertLot($lot, available: 90, reserved: 10, sold: 5);
    }

    public function test_update_never_references_a_foreign_lot(): void
    {
        $own = $this->makeLot($this->producer, 'Own Lot');
        $foreign = $this->makeLot($this->other, 'Foreign Lot');
        $invoice = $this->createOwnInvoice([$this->wineItem($own->id, 5)]);

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('items', [$this->wineItem($foreign->id, 5)])
            ->call('update');

        $this->assertSame(0, InvoiceItem::where('wine_lot_id', $foreign->id)->count());
        $this->assertLot($foreign, available: 90, reserved: 10, sold: 5);
    }

    public function test_delivering_never_moves_the_stock_of_a_foreign_lot(): void
    {
        $lot = $this->makeLot($this->other, 'Foreign Lot');
        $this->submitCreate([$this->wineItem($lot->id, 5)]);

        if ($invoice = $this->latestOwnInvoice()) {
            $this->changeDelivery($invoice, 'delivered');
        }

        $this->assertLot($lot, available: 90, reserved: 10, sold: 5);
    }

    public function test_cancelling_never_moves_the_stock_of_a_foreign_lot(): void
    {
        $lot = $this->makeLot($this->other, 'Foreign Lot');
        $this->submitCreate([$this->wineItem($lot->id, 5)]);

        if ($invoice = $this->latestOwnInvoice()) {
            $this->changeDelivery($invoice, 'cancelled');
        }

        $this->assertLot($lot, available: 90, reserved: 10, sold: 5);
    }

    public function test_editing_never_moves_the_stock_of_a_foreign_lot(): void
    {
        $lot = $this->makeLot($this->other, 'Foreign Lot');
        $this->submitCreate([$this->wineItem($lot->id, 5)]);

        if ($invoice = $this->latestOwnInvoice()) {
            Livewire::test(Edit::class, ['invoice' => $invoice])
                ->set('items', [$this->serviceItem()])
                ->call('update');
        }

        $this->assertLot($lot, available: 90, reserved: 10, sold: 5);
    }

    public function test_delivering_an_own_lot_sent_as_another_concept_leaves_nothing_reserved(): void
    {
        $lot = $this->makeLot($this->producer, 'Own Lot');
        $this->submitCreate([array_merge($this->wineItem($lot->id, 5), ['concept_type' => 'other'])]);

        if ($invoice = $this->latestOwnInvoice()) {
            $this->changeDelivery($invoice, 'delivered');
            $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        }

        $this->assertEquals(10, (float) $lot->fresh()->reserved_quantity);
    }

    public function test_delivering_never_moves_a_foreign_lot_attached_to_an_own_harvest_line(): void
    {
        $lot = $this->makeLot($this->other, 'Foreign Lot');
        $harvest = $this->makeHarvest($this->producer, 'Own Plot Name');
        $this->submitCreate([array_merge(
            $this->wineItem($lot->id, 5),
            ['harvest_id' => $harvest->id, 'unit' => 'kg'],
        )]);

        if ($invoice = $this->latestOwnInvoice()) {
            $this->changeDelivery($invoice, 'delivered');
            $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        }

        $this->assertLot($lot, available: 90, reserved: 10, sold: 5);
    }

    public function test_create_with_an_own_harvest_reserves_its_stock(): void
    {
        $harvest = $this->makeHarvest($this->producer, 'Own Plot Name');

        $this->createOwnInvoice([$this->harvestItem($harvest->id, 50)]);

        $this->assertEquals(50, (float) HarvestStock::where('harvest_id', $harvest->id)->latest('id')->value('reserved_qty'));
    }

    public function test_an_own_lot_can_be_added_to_the_form(): void
    {
        $lot = $this->makeLot($this->producer, 'Own Lot Name');

        $items = Livewire::test(Create::class)
            ->set('selectedLotId', (string) $lot->id)
            ->call('addWineToInvoice')
            ->get('items');

        $this->assertSame([$lot->id], array_column($items, 'wine_lot_id'));
    }

    public function test_edit_form_of_an_own_invoice_is_reachable(): void
    {
        $invoice = $this->createOwnInvoice([$this->serviceItem()]);

        $this->get(route('producer.invoices.mixed.edit', $invoice->id))->assertOk();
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

    private function assertNoForeignAddressData(): void
    {
        $foreign = [
            'client_address_id' => $this->foreignAddress->id,
            'billing_address' => 'Foreign Street 1',
            'billing_first_name' => 'Foreign Contact',
            'billing_email' => 'foreign-address@example.test',
            'billing_phone' => '000000002',
        ];

        $leaked = Invoice::where('user_id', $this->producer->id)->get()
            ->flatMap(fn (Invoice $invoice) => array_keys(array_filter(
                $foreign,
                fn ($value, $column) => (string) $invoice->{$column} === (string) $value,
                ARRAY_FILTER_USE_BOTH,
            )))
            ->unique()
            ->values()
            ->all();

        $this->assertSame([], $leaked, 'Invoice columns holding data of another producer: '.implode(', ', $leaked));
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
