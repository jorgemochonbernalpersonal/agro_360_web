<?php

namespace Tests\Concurrency;

use App\Models\Invoice;
use App\Models\InvoicingSetting;

class WineryRectificationRaceTest extends ConcurrencyTestCase
{
    use RacesNumbering;

    public function test_double_winery_rectification_creates_exactly_one_document(): void
    {
        $invoice = $this->sentInvoiceWithLine('wine_sale');
        InvoicingSetting::getOrCreateForUser($this->winery->id)->update(['invoice_counter' => 100]);
        $before = (int) InvoicingSetting::getOrCreateForUser($this->winery->id)->invoice_counter;

        $results = $this->raceNumbering(
            ['action' => 'rectify_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
            ['action' => 'rectify_winery', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
        );

        $this->assertOverlapped($results);
        $this->assertSame(1, Invoice::where('corrected_invoice_id', $invoice->id)->count());
        $this->assertSame($before + 1, (int) InvoicingSetting::where('user_id', $this->winery->id)->value('invoice_counter'));
    }
}
