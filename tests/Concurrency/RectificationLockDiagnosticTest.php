<?php

namespace Tests\Concurrency;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoicingSetting;

class RectificationLockDiagnosticTest extends ConcurrencyTestCase
{
    use RacesNumbering;

    public function test_diagnostic_range_count_after_the_row_lock_deadlocks_two_rectifications_of_different_invoices(): void
    {
        [$first, $second] = [$this->sentInvoice('FAC-2026-0001'), $this->sentInvoice('FAC-2026-0002')];

        $results = $this->raceNumbering(
            ['action' => 'probe_range', 'invoice' => $first->id, 'barrier' => 'invoices.*for update'],
            ['action' => 'probe_range', 'invoice' => $second->id, 'barrier' => 'invoices.*for update'],
        );

        $outcomes = array_column($results, 'result');
        $deadlocks = array_filter($outcomes, fn ($result) => str_contains($result, 'Deadlock'));
        $this->assertCount(1, $deadlocks, 'Engine victim expected: '.json_encode($outcomes));
        $this->assertContains('ok', $outcomes);
    }

    public function test_row_lock_on_a_counter_after_the_invoice_lock_serializes_without_deadlock(): void
    {
        [$first, $second] = [$this->sentInvoice('FAC-2026-0003'), $this->sentInvoice('FAC-2026-0004')];
        $before = (int) InvoicingSetting::getOrCreateForUser($this->winery->id)->invoice_counter;

        $results = $this->raceNumbering(
            ['action' => 'probe_counter', 'invoice' => $first->id, 'barrier' => 'invoices.*for update'],
            ['action' => 'probe_counter', 'invoice' => $second->id, 'barrier' => 'invoices.*for update'],
        );

        $this->assertSame(['ok', 'ok'], array_column($results, 'result'));
        $this->assertSame($before + 2, (int) InvoicingSetting::where('user_id', $this->winery->id)->value('invoice_counter'));
    }

    private function sentInvoice(string $number): Invoice
    {
        return Invoice::factory()->create([
            'user_id' => $this->winery->id,
            'client_id' => Client::factory()->create(['user_id' => $this->winery->id])->id,
            'status' => 'sent',
            'corrective' => false,
            'corrected_invoice_id' => null,
            'invoice_number' => $number,
            'invoice_date' => '2026-10-01',
        ]);
    }
}
