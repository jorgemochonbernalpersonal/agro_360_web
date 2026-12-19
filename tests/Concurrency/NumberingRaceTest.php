<?php

namespace Tests\Concurrency;

use App\Models\DocumentSeries;
use App\Models\Invoice;
use App\Models\InvoicingSetting;
use App\Models\User;

class NumberingRaceTest extends ConcurrencyTestCase
{
    use RacesNumbering;

    public function test_two_processes_drawing_from_the_user_sequence_get_distinct_consecutive_numbers(): void
    {
        $before = (int) User::whereKey($this->winery->id)->value('harvest_sale_seq');

        $results = $this->raceNumbering(
            ['action' => 'sequence', 'barrier' => 'users.*for update'],
            ['action' => 'sequence', 'barrier' => 'users.*for update'],
        );

        $this->assertSame(['ok', 'ok'], array_column($results, 'result'));
        $numbers = array_column($results, 'number');
        $this->assertCount(2, array_unique($numbers));
        $suffixes = array_map(fn ($n) => (int) substr($n, -4), $numbers);
        sort($suffixes);
        $this->assertSame([$before + 1, $before + 2], $suffixes);
        $this->assertSame($before + 2, (int) User::whereKey($this->winery->id)->value('harvest_sale_seq'));
        $this->assertSame(2, Invoice::where('user_id', $this->winery->id)->whereIn('invoice_number', $numbers)->count());
    }

    public function test_two_processes_drawing_from_the_invoicing_settings_counter_get_distinct_codes(): void
    {
        $settings = InvoicingSetting::getOrCreateForUser($this->winery->id);
        $before = (int) $settings->fresh()->invoice_counter;

        $results = $this->raceNumbering(
            ['action' => 'settings', 'barrier' => 'invoicing_settings.*for update'],
            ['action' => 'settings', 'barrier' => 'invoicing_settings.*for update'],
        );

        $this->assertSame(['ok', 'ok'], array_column($results, 'result'));
        $this->assertCount(2, array_unique(array_column($results, 'number')));
        $this->assertSame($before + 2, (int) $settings->fresh()->invoice_counter);
    }

    public function test_database_rejects_the_same_number_for_the_same_user_when_two_processes_insert_it(): void
    {
        $results = $this->raceNumbering(
            ['action' => 'fixed', 'number' => 'DUP-2026-0001', 'barrier' => 'insert into .invoices'],
            ['action' => 'fixed', 'number' => 'DUP-2026-0001', 'barrier' => 'insert into .invoices'],
        );

        $outcomes = array_column($results, 'result');
        sort($outcomes);
        $this->assertSame(['duplicate', 'ok'], $outcomes);
        $this->assertSame(1, Invoice::where('user_id', $this->winery->id)->where('invoice_number', 'DUP-2026-0001')->count());
    }

    public function test_two_rectifications_of_different_invoices_both_succeed_with_consecutive_numbers(): void
    {
        [$first, $second] = [$this->sentInvoiceWithLine(), $this->sentInvoiceWithLine()];

        $results = $this->raceNumbering(
            ['action' => 'rectify', 'invoice' => $first->id, 'date' => '2026-11-02', 'barrier' => 'from .document_series.'],
            ['action' => 'rectify', 'invoice' => $second->id, 'date' => '2026-11-02', 'barrier' => 'from .document_series.'],
        );

        $this->assertOverlapped($results);
        $this->assertSame(['ok', 'ok'], array_column($results, 'result'));
        $this->assertSame(2, Invoice::where('user_id', $this->winery->id)->where('corrective', true)->count());
        $numbers = Invoice::whereIn('corrected_invoice_id', [$first->id, $second->id])->pluck('invoice_number')->sort()->values()->all();
        $this->assertCount(2, $numbers);
        $this->assertSame(1, (int) substr($numbers[1], -4) - (int) substr($numbers[0], -4));
    }

    public function test_two_rectifications_with_an_existing_series_row_both_succeed_without_deadlock(): void
    {
        [$first, $second] = [$this->sentInvoiceWithLine(), $this->sentInvoiceWithLine()];
        DocumentSeries::create(['user_id' => $this->winery->id, 'series' => 'R-', 'year' => 2026, 'last_number' => 7]);

        $results = $this->raceNumbering(
            ['action' => 'rectify', 'invoice' => $first->id, 'date' => '2026-11-02', 'barrier' => 'from .document_series.'],
            ['action' => 'rectify', 'invoice' => $second->id, 'date' => '2026-11-02', 'barrier' => 'from .document_series.'],
        );

        $this->assertOverlapped($results);
        $this->assertSame(['ok', 'ok'], array_column($results, 'result'));
        $numbers = Invoice::whereIn('corrected_invoice_id', [$first->id, $second->id])->pluck('invoice_number')->sort()->values()->all();
        $this->assertSame(['R-2026-0008', 'R-2026-0009'], $numbers);
    }

    public function test_three_processes_creating_the_same_series_never_duplicate_or_lose_the_counter(): void
    {
        $spec = ['action' => 'allocate', 'date' => '2026-11-02', 'barrier' => 'from .document_series.'];

        $results = $this->raceNumbering($spec, $spec, $spec);

        $this->assertOverlapped($results);
        $ok = array_values(array_filter($results, fn ($r) => $r['result'] === 'ok'));
        $failed = array_values(array_filter($results, fn ($r) => $r['result'] !== 'ok'));
        foreach ($failed as $result) {
            $this->assertStringContainsString('DocumentNumberException', $result['result']);
        }
        $this->assertNotEmpty($ok);
        $numbers = Invoice::where('user_id', $this->winery->id)->where('invoice_number', 'like', 'R-2026-%')->pluck('invoice_number')->sort()->values()->all();
        $this->assertCount(count($ok), $numbers);
        $this->assertSame(array_unique($numbers), $numbers);
        $expected = array_map(fn ($n) => sprintf('R-2026-%04d', $n), range(1, count($ok)));
        $this->assertSame($expected, $numbers);
        $this->assertSame(count($ok), (int) DocumentSeries::where('user_id', $this->winery->id)->where('series', 'R-')->where('year', 2026)->value('last_number'));
        $this->assertSame(1, DocumentSeries::where('user_id', $this->winery->id)->where('series', 'R-')->where('year', 2026)->count());
    }

    public function test_two_rectifications_of_the_same_invoice_create_exactly_one_document(): void
    {
        $invoice = $this->sentInvoiceWithLine();

        $results = $this->raceNumbering(
            ['action' => 'rectify', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
            ['action' => 'rectify', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'from .invoices.'],
        );

        $this->assertOverlapped($results);
        $this->assertSame(1, Invoice::where('corrected_invoice_id', $invoice->id)->count());
        $this->assertMatchesRegularExpression('/^R-2026-\d{4}$/', Invoice::where('corrected_invoice_id', $invoice->id)->value('invoice_number'));
    }
}
