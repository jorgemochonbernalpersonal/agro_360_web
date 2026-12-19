<?php

namespace Tests\Feature\Billing;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ProductLot;
use App\Models\User;

trait CreatesLotInvoices
{
    private User $issuer;

    private ProductLot $lot;

    private function actingAsIssuer(string $role): void
    {
        $this->issuer = User::factory()->create(['role' => $role, 'email_verified_at' => now()]);
        $this->actingAs($this->issuer);
        $this->lot = ProductLot::create([
            'user_id' => $this->issuer->id, 'name' => 'Lote', 'unit' => 'botellas', 'status' => 'available',
            'initial_quantity' => 100, 'available_quantity' => 80, 'reserved_quantity' => 20, 'sold_quantity' => 0,
        ]);
    }

    private function lotInvoice(string $type, array $attributes = []): Invoice
    {
        $invoice = Invoice::factory()->create($attributes + [
            'user_id' => $this->issuer->id,
            'client_id' => Client::factory()->create(['user_id' => $this->issuer->id])->id,
            'invoice_type' => $type,
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'payment_type' => null,
            'payment_date' => null,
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

        return $invoice->fresh();
    }

    private function assertLot(float $available, float $reserved, float $sold): void
    {
        $lot = $this->lot->fresh();

        $this->assertEquals(
            [$available, $reserved, $sold],
            [(float) $lot->available_quantity, (float) $lot->reserved_quantity, (float) $lot->sold_quantity],
        );
    }
}
