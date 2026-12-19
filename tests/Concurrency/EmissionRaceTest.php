<?php

namespace Tests\Concurrency;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoicingSetting;

class EmissionRaceTest extends ConcurrencyTestCase
{
    use RacesNumbering;

    public function test_double_emission_from_the_invoice_list_consumes_exactly_one_number(): void
    {
        $invoice = $this->draft('standard');
        $before = (int) InvoicingSetting::getOrCreateForUser($this->winery->id)->invoice_counter;

        $results = $this->raceNumbering(
            ['action' => 'emit_index', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
            ['action' => 'emit_index', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
        );

        $this->assertOverlapped($results);
        $this->assertSame($before + 1, (int) InvoicingSetting::where('user_id', $this->winery->id)->value('invoice_counter'));
    }

    public function test_double_emission_of_a_product_sale_consumes_exactly_one_number(): void
    {
        $invoice = $this->draft('wine_sale');
        $before = (int) InvoicingSetting::getOrCreateForUser($this->winery->id)->invoice_counter;

        $results = $this->raceNumbering(
            ['action' => 'emit_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
            ['action' => 'emit_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
        );

        $this->assertOverlapped($results);
        $invoice->refresh();
        $this->assertSame('sent', $invoice->status);
        $this->assertMatchesRegularExpression('/^FAC-\d{4}-'.str_pad((string) $before, 4, '0', STR_PAD_LEFT).'$/', $invoice->invoice_number);
        $this->assertSame($before + 1, (int) InvoicingSetting::where('user_id', $this->winery->id)->value('invoice_counter'));
    }

    public function test_double_emission_of_a_producer_invoice_consumes_exactly_one_number(): void
    {
        $invoice = $this->draft('producer_sale');
        $before = (int) InvoicingSetting::getOrCreateForUser($this->winery->id)->invoice_counter;

        $results = $this->raceNumbering(
            ['action' => 'emit_producer', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
            ['action' => 'emit_producer', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
        );

        $this->assertOverlapped($results);
        $invoice->refresh();
        $this->assertSame('sent', $invoice->status);
        $this->assertMatchesRegularExpression('/^FAC-\d{4}-'.str_pad((string) $before, 4, '0', STR_PAD_LEFT).'$/', $invoice->invoice_number);
        $this->assertSame($before + 1, (int) InvoicingSetting::where('user_id', $this->winery->id)->value('invoice_counter'));
    }

    private function draft(string $type): Invoice
    {
        return Invoice::factory()->create([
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
    }
}
