<?php

namespace Tests\Concurrency;

use App\Models\Invoice;
use App\Models\InvoicingSetting;

class WineryRectificationRaceTest extends ConcurrencyTestCase
{
    use RacesNumbering;

    public function test_diagnostic_double_winery_rectification_keeps_unique_numbers_and_complete_documents(): void
    {
        $invoice = $this->sentInvoiceWithLine('wine_sale');
        InvoicingSetting::getOrCreateForUser($this->winery->id)->update(['invoice_counter' => 100]);

        $this->raceNumbering(
            ['action' => 'rectify_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoicing_settings'],
            ['action' => 'rectify_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoicing_settings'],
        );

        $correctives = Invoice::where('corrected_invoice_id', $invoice->id)->get();
        $this->assertGreaterThanOrEqual(1, $correctives->count());
        $this->assertSame($correctives->count(), $correctives->pluck('invoice_number')->unique()->count());
        if (getenv('CONCURRENCY_VERBOSE')) {
            fwrite(STDERR, "\nwinery rectifications of one invoice: {$correctives->count()}");
        }
    }

    public function test_acceptance_double_winery_rectification_creates_exactly_one_document(): void
    {
        $this->markTestIncomplete('Desired behavior pending U5-B: the winery rectification checks "already rectified" before its transaction and does not lock the original.');

        $invoice = $this->sentInvoiceWithLine('wine_sale');
        InvoicingSetting::getOrCreateForUser($this->winery->id)->update(['invoice_counter' => 100]);
        $before = (int) InvoicingSetting::getOrCreateForUser($this->winery->id)->invoice_counter;

        $this->raceNumbering(
            ['action' => 'rectify_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoicing_settings'],
            ['action' => 'rectify_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoicing_settings'],
        );

        $this->assertSame(1, Invoice::where('corrected_invoice_id', $invoice->id)->count());
        $this->assertSame($before + 1, (int) InvoicingSetting::where('user_id', $this->winery->id)->value('invoice_counter'));
    }
}
