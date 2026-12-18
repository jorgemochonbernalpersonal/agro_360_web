<?php

namespace Tests\Concurrency;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoicingSetting;

class EmissionRaceTest extends ConcurrencyTestCase
{
    use RacesNumbering;

    public function test_diagnostic_double_emission_from_the_invoice_list_keeps_one_invoice_and_unique_numbers(): void
    {
        $invoice = $this->draft('standard');
        $before = (int) InvoicingSetting::getOrCreateForUser($this->winery->id)->invoice_counter;

        $this->raceNumbering(
            ['action' => 'emit_index', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoicing_settings'],
            ['action' => 'emit_index', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoicing_settings'],
        );

        $invoice->refresh();
        $this->assertSame('sent', $invoice->status);
        $this->assertNotEmpty($invoice->invoice_number);
        $numbers = Invoice::where('user_id', $this->winery->id)->whereNotNull('invoice_number')->pluck('invoice_number');
        $this->assertSame($numbers->count(), $numbers->unique()->count());
        if (getenv('CONCURRENCY_VERBOSE')) {
            $after = (int) InvoicingSetting::where('user_id', $this->winery->id)->value('invoice_counter');
            fwrite(STDERR, "\nlist emission: number {$invoice->invoice_number}, counter consumed ".($after - $before));
        }
    }

    public function test_acceptance_double_emission_from_the_invoice_list_consumes_exactly_one_number(): void
    {
        $this->markTestIncomplete('Desired behavior pending U5-B: the list emission reads the draft without locking it, so two simultaneous emissions consume two numbers.');

        $invoice = $this->draft('standard');
        $before = (int) InvoicingSetting::getOrCreateForUser($this->winery->id)->invoice_counter;

        $this->raceNumbering(
            ['action' => 'emit_index', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoicing_settings'],
            ['action' => 'emit_index', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoicing_settings'],
        );

        $this->assertSame($before + 1, (int) InvoicingSetting::where('user_id', $this->winery->id)->value('invoice_counter'));
    }

    public function test_double_emission_of_a_product_sale_consumes_exactly_one_number(): void
    {
        $invoice = $this->draft('wine_sale');
        $before = (int) InvoicingSetting::getOrCreateForUser($this->winery->id)->invoice_counter;

        $this->raceNumbering(
            ['action' => 'emit_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoices.*for update'],
            ['action' => 'emit_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoices.*for update'],
        );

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
