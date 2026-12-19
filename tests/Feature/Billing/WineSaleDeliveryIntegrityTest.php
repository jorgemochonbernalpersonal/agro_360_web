<?php

namespace Tests\Feature\Billing;

use App\Livewire\Winery\Billing\ProductSale\Edit;
use App\Livewire\Winery\Billing\ProductSale\Index;
use App\Models\Invoice;
use App\Models\InvoiceStockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class WineSaleDeliveryIntegrityTest extends TestCase
{
    use CreatesLotInvoices, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsIssuer('winery');
    }

    public function test_a_stale_screen_cannot_deliver_the_same_sale_twice(): void
    {
        $invoice = $this->lotInvoice('wine_sale');
        $stale = $this->pendingDelivery($invoice, 'delivered');

        $this->pendingDelivery($invoice, 'delivered')->call('confirmDeliveryStatus');
        $stale->call('confirmDeliveryStatus');

        $this->assertLot(available: 80, reserved: 10, sold: 10);
        $this->assertSame(1, InvoiceStockMovement::where('invoice_id', $invoice->id)->count());
    }

    public function test_the_list_cannot_deliver_a_cancelled_delivery(): void
    {
        $invoice = $this->lotInvoice('wine_sale');
        $this->pendingDelivery($invoice, 'cancelled')->call('confirmDeliveryStatus');

        Livewire::test(Index::class)->call('markDelivered', $invoice->id);

        $this->assertSame('cancelled', $invoice->fresh()->delivery_status);
        $this->assertLot(available: 90, reserved: 10, sold: 0);
    }

    public function test_cancelling_the_document_after_its_delivery_releases_the_stock_once(): void
    {
        $invoice = $this->lotInvoice('wine_sale');
        $this->pendingDelivery($invoice, 'cancelled')->call('confirmDeliveryStatus');

        Livewire::test(Index::class)->call('cancel', $invoice->id);

        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertLot(available: 90, reserved: 10, sold: 0);
    }

    public function test_rectifying_a_sale_with_a_cancelled_delivery_releases_nothing_again(): void
    {
        $invoice = $this->lotInvoice('wine_sale', ['status' => 'sent', 'invoice_number' => 'FAC-2026-0900']);
        $this->pendingDelivery($invoice, 'cancelled')->call('confirmDeliveryStatus');

        Livewire::test(Index::class)
            ->call('openCorrectiveModal', $invoice->id)
            ->call('confirmCorrective');

        $this->assertTrue(Invoice::where('corrected_invoice_id', $invoice->id)->exists());
        $this->assertLot(available: 90, reserved: 10, sold: 0);
    }

    public function test_the_list_still_delivers_and_cancels_pending_sales(): void
    {
        $delivered = $this->lotInvoice('wine_sale');
        $cancelled = $this->lotInvoice('wine_sale');

        Livewire::test(Index::class)->call('markDelivered', $delivered->id)->call('cancel', $cancelled->id);

        $this->assertSame('delivered', $delivered->fresh()->delivery_status);
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertLot(available: 90, reserved: 0, sold: 10);
    }

    private function pendingDelivery(Invoice $invoice, string $status): Testable
    {
        return Livewire::test(Edit::class, ['id' => $invoice->id])
            ->set('delivery_status', $status)
            ->call('saveStatuses')
            ->assertSet('showDeliveryModal', true);
    }
}
