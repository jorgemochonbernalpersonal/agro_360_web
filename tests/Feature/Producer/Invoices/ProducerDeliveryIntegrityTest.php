<?php

namespace Tests\Feature\Producer\Invoices;

use App\Livewire\Producer\Invoices\Edit;
use App\Livewire\Viticulturist\Invoices\Edit as ViticulturistEdit;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceStockMovement;
use App\Models\ProductLot;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\ProducerTestCase;

class ProducerDeliveryIntegrityTest extends ProducerTestCase
{
    private User $producer;

    private ProductLot $lot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->producer = $this->makeProducer();
        $this->actingAs($this->producer);
        $this->lot = ProductLot::create([
            'user_id' => $this->producer->id,
            'name' => 'Lote entregas',
            'unit' => 'botellas',
            'initial_quantity' => 100,
            'available_quantity' => 80,
            'reserved_quantity' => 20,
            'sold_quantity' => 0,
            'status' => 'available',
        ]);
    }

    public function test_a_stale_screen_cannot_deliver_the_same_invoice_twice(): void
    {
        $invoice = $this->invoiceWithLot();
        $stale = $this->pendingChange($invoice, 'delivered');

        $this->pendingChange($invoice, 'delivered')->call('confirmDeliveryStatus');
        $stale->call('confirmDeliveryStatus');

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        $this->assertLot(available: 80, reserved: 10, sold: 10);
        $this->assertSame(1, InvoiceStockMovement::where('invoice_id', $invoice->id)->count());
        $stale->assertSet('delivery_status', 'delivered')->assertSet('showDeliveryModal', false);
    }

    public function test_a_stale_screen_cannot_cancel_the_same_delivery_twice(): void
    {
        $invoice = $this->invoiceWithLot();
        $stale = $this->pendingChange($invoice, 'cancelled');

        $this->pendingChange($invoice, 'cancelled')->call('confirmDeliveryStatus');
        $stale->call('confirmDeliveryStatus');

        $this->assertLot(available: 90, reserved: 10, sold: 0);
        $this->assertSame(1, InvoiceStockMovement::where('invoice_id', $invoice->id)->count());
    }

    public function test_a_cancelled_delivery_cannot_be_delivered_afterwards(): void
    {
        $invoice = $this->invoiceWithLot();
        $stale = $this->pendingChange($invoice, 'delivered');

        $this->pendingChange($invoice, 'cancelled')->call('confirmDeliveryStatus');
        $stale->call('confirmDeliveryStatus');

        $this->assertSame('cancelled', $invoice->fresh()->delivery_status);
        $this->assertLot(available: 90, reserved: 10, sold: 0);
    }

    public function test_saving_statuses_from_a_stale_screen_cannot_reopen_a_delivery(): void
    {
        $invoice = $this->invoiceWithLot();
        $stale = Livewire::test(Edit::class, ['invoice' => $invoice]);

        $this->pendingChange($invoice, 'delivered')->call('confirmDeliveryStatus');
        $stale->call('saveStatuses');

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        $stale->assertSet('delivery_status', 'delivered');
    }

    public function test_the_delivery_of_a_cancelled_document_cannot_change(): void
    {
        $invoice = $this->invoiceWithLot();
        $stale = $this->pendingChange($invoice, 'delivered');
        Invoice::whereKey($invoice->id)->update(['status' => 'cancelled']);

        $stale->call('confirmDeliveryStatus');

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertLot(available: 80, reserved: 20, sold: 0);
    }

    public function test_an_unknown_delivery_status_is_not_persisted(): void
    {
        $invoice = $this->invoiceWithLot();

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('delivery_status', 'lost')
            ->call('saveStatuses');

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
    }

    public function test_saving_payment_of_a_pending_delivery_still_works(): void
    {
        $invoice = $this->invoiceWithLot(status: 'sent');

        Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('payment_status', 'overdue')
            ->call('saveStatuses');

        $this->assertSame('overdue', $invoice->fresh()->payment_status);
        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertLot(available: 80, reserved: 20, sold: 0);
    }

    public function test_a_stale_viticulturist_screen_cannot_reopen_a_producer_delivery(): void
    {
        $invoice = $this->invoiceWithLot();
        $stale = Livewire::test(ViticulturistEdit::class, ['invoice' => $invoice->fresh()]);

        $this->pendingChange($invoice, 'delivered')->call('confirmDeliveryStatus');
        $stale->call('saveStatuses');

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        $stale->assertSet('delivery_status', 'delivered');
    }

    public function test_a_rectified_original_cannot_be_delivered(): void
    {
        $invoice = $this->invoiceWithLot(status: 'sent');
        $open = $this->pendingChange($invoice, 'delivered');
        Invoice::factory()->create([
            'user_id' => $this->producer->id,
            'client_id' => $invoice->client_id,
            'invoice_type' => 'producer_sale',
            'status' => 'sent',
            'corrective' => true,
            'corrected_invoice_id' => $invoice->id,
        ]);

        $open->call('confirmDeliveryStatus');

        $this->assertSame('pending', $invoice->fresh()->delivery_status);
        $this->assertLot(available: 80, reserved: 20, sold: 0);
    }

    public function test_a_delivery_in_transit_can_still_be_delivered_and_paid(): void
    {
        $invoice = $this->invoiceWithLot(status: 'sent');
        Invoice::whereKey($invoice->id)->update(['delivery_status' => 'in_transit']);

        $this->pendingChange($invoice, 'delivered')->call('confirmDeliveryStatus');
        Livewire::test(Edit::class, ['invoice' => $invoice])->set('payment_status', 'overdue')->call('saveStatuses');

        $this->assertSame('delivered', $invoice->fresh()->delivery_status);
        $this->assertSame('overdue', $invoice->fresh()->payment_status);
        $this->assertLot(available: 80, reserved: 10, sold: 10);
    }

    private function pendingChange(Invoice $invoice, string $status): Testable
    {
        return Livewire::test(Edit::class, ['invoice' => $invoice])
            ->set('delivery_status', $status)
            ->call('saveStatuses')
            ->assertSet('showDeliveryModal', true);
    }

    private function assertLot(float $available, float $reserved, float $sold): void
    {
        $lot = $this->lot->fresh();

        $this->assertEquals($available, (float) $lot->available_quantity);
        $this->assertEquals($reserved, (float) $lot->reserved_quantity);
        $this->assertEquals($sold, (float) $lot->sold_quantity);
    }

    private function invoiceWithLot(string $status = 'draft'): Invoice
    {
        $invoice = Invoice::factory()->create([
            'user_id' => $this->producer->id,
            'client_id' => Client::factory()->create(['user_id' => $this->producer->id])->id,
            'invoice_type' => 'producer_sale',
            'status' => $status,
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
            'corrective' => false,
            'corrected_invoice_id' => null,
            'invoice_number' => null,
            'subtotal' => 100, 'tax_base' => 100, 'tax_amount' => 21, 'total_amount' => 121, 'discount_amount' => 0,
        ]);
        InvoiceItem::withoutEvents(fn () => InvoiceItem::create([
            'invoice_id' => $invoice->id, 'concept_type' => 'wine', 'wine_lot_id' => $this->lot->id, 'name' => 'Vino',
            'quantity' => 10, 'unit_price' => 10, 'discount_percentage' => 0, 'discount_amount' => 0, 'tax_rate' => 21,
            'tax_base' => 100, 'tax_amount' => 21, 'subtotal' => 100, 'total' => 121,
        ]));

        return $invoice;
    }
}
