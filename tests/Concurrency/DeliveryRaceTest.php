<?php

namespace Tests\Concurrency;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceStockMovement;
use App\Models\ProductLot;

class DeliveryRaceTest extends ConcurrencyTestCase
{
    use RacesNumbering;

    public function test_two_simultaneous_delivery_confirmations_move_the_stock_once(): void
    {
        $this->assertSingleMovement('delivered', available: 80, reserved: 10, sold: 10);
    }

    public function test_two_simultaneous_delivery_cancellations_release_the_stock_once(): void
    {
        $this->assertSingleMovement('cancelled', available: 90, reserved: 10, sold: 0);
    }

    public function test_two_simultaneous_winery_confirmations_move_the_stock_once(): void
    {
        $this->assertSingleMovement('delivered', available: 80, reserved: 10, sold: 10, type: 'wine_sale', action: 'deliver_winery');
    }

    private function assertSingleMovement(
        string $status,
        float $available,
        float $reserved,
        float $sold,
        string $type = 'producer_sale',
        string $action = 'deliver_producer',
    ): void {
        $lot = ProductLot::create([
            'user_id' => $this->winery->id, 'name' => 'Lote carrera', 'unit' => 'botellas', 'status' => 'available',
            'initial_quantity' => 100, 'available_quantity' => 80, 'reserved_quantity' => 20, 'sold_quantity' => 0,
        ]);
        $invoice = $this->draftWithLot($lot, $type);
        $spec = ['action' => $action, 'invoice' => $invoice->id, 'status' => $status, 'barrier' => 'from .invoices.'];

        $results = $this->raceNumbering($spec, $spec);

        $this->assertOverlapped($results);
        $outcomes = array_column($results, 'result');
        sort($outcomes);
        $this->assertStringContainsString('La entrega ya se hab', $outcomes[0]);
        $this->assertSame('ok', $outcomes[1]);
        $lot->refresh();
        $this->assertEquals($available, (float) $lot->available_quantity);
        $this->assertEquals($reserved, (float) $lot->reserved_quantity);
        $this->assertEquals($sold, (float) $lot->sold_quantity);
        $this->assertSame(1, InvoiceStockMovement::where('invoice_id', $invoice->id)->count());
        $this->assertSame($status, $invoice->fresh()->delivery_status);
    }

    private function draftWithLot(ProductLot $lot, string $type): Invoice
    {
        $invoice = Invoice::factory()->create([
            'user_id' => $this->winery->id,
            'client_id' => Client::factory()->create(['user_id' => $this->winery->id])->id,
            'invoice_type' => $type,
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
            'corrective' => false,
            'corrected_invoice_id' => null,
            'invoice_number' => null,
            'subtotal' => 100, 'tax_base' => 100, 'tax_amount' => 21, 'total_amount' => 121, 'discount_amount' => 0,
        ]);
        InvoiceItem::withoutEvents(fn () => InvoiceItem::create([
            'invoice_id' => $invoice->id, 'concept_type' => 'wine', 'wine_lot_id' => $lot->id, 'name' => 'Vino',
            'quantity' => 10, 'unit_price' => 10, 'discount_percentage' => 0, 'discount_amount' => 0, 'tax_rate' => 21,
            'tax_base' => 100, 'tax_amount' => 21, 'subtotal' => 100, 'total' => 121,
        ]));

        return $invoice;
    }
}
