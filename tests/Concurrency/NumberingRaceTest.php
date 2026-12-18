<?php

namespace Tests\Concurrency;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicingSetting;
use App\Models\User;

class NumberingRaceTest extends ConcurrencyTestCase
{
    private int $sequence = 0;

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

    public function test_diagnostic_rectifications_of_different_invoices_keep_integrity_even_if_one_is_lost(): void
    {
        [$first, $second] = [$this->sentInvoiceWithLine(), $this->sentInvoiceWithLine()];

        $this->raceNumbering(
            ['action' => 'rectify', 'invoice' => $first->id, 'date' => '2026-11-02', 'barrier' => 'invoices.*for update'],
            ['action' => 'rectify', 'invoice' => $second->id, 'date' => '2026-11-02', 'barrier' => 'invoices.*for update'],
        );

        $correctives = Invoice::where('user_id', $this->winery->id)->where('corrective', true)->get();
        $this->assertGreaterThanOrEqual(1, $correctives->count());
        $this->assertSame($correctives->count(), $correctives->pluck('invoice_number')->unique()->count());
        foreach ($correctives as $corrective) {
            $this->assertSame(1, $corrective->items()->count(), "Corrective {$corrective->invoice_number} must not be half-created.");
        }
        if (getenv('CONCURRENCY_VERBOSE')) {
            fwrite(STDERR, "\nrectifications created: {$correctives->count()} of 2");
        }
    }

    public function test_acceptance_two_rectifications_of_different_invoices_both_succeed(): void
    {
        $this->markTestIncomplete('Desired behavior pending AGRO-BILLING-RECTIFICATION-INTEGRITY-01: one of the two simultaneous rectifications is currently lost.');

        [$first, $second] = [$this->sentInvoiceWithLine(), $this->sentInvoiceWithLine()];

        $results = $this->raceNumbering(
            ['action' => 'rectify', 'invoice' => $first->id, 'date' => '2026-11-02', 'barrier' => 'invoices.*for update'],
            ['action' => 'rectify', 'invoice' => $second->id, 'date' => '2026-11-02', 'barrier' => 'invoices.*for update'],
        );

        $this->assertSame(['ok', 'ok'], array_column($results, 'result'));
        $this->assertSame(2, Invoice::where('user_id', $this->winery->id)->where('corrective', true)->count());
    }

    public function test_two_rectifications_of_the_same_invoice_create_exactly_one_document(): void
    {
        $invoice = $this->sentInvoiceWithLine();

        $this->raceNumbering(
            ['action' => 'rectify', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoices.*for update'],
            ['action' => 'rectify', 'invoice' => $invoice->id, 'date' => '2026-11-02', 'barrier' => 'invoices.*for update'],
        );

        $this->assertSame(1, Invoice::where('corrected_invoice_id', $invoice->id)->count());
    }

    private function sentInvoiceWithLine(): Invoice
    {
        $invoice = Invoice::factory()->create([
            'user_id' => $this->winery->id,
            'client_id' => Client::factory()->create(['user_id' => $this->winery->id])->id,
            'status' => 'sent',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
            'corrective' => false,
            'corrected_invoice_id' => null,
            'invoice_number' => 'FAC-2026-'.str_pad((string) ++$this->sequence, 4, '0', STR_PAD_LEFT),
            'subtotal' => 100, 'tax_base' => 100, 'tax_amount' => 21, 'total_amount' => 121, 'discount_amount' => 0,
        ]);
        InvoiceItem::withoutEvents(fn () => InvoiceItem::create([
            'invoice_id' => $invoice->id, 'concept_type' => 'other', 'name' => 'Servicio', 'quantity' => 1, 'unit_price' => 100,
            'discount_percentage' => 0, 'discount_amount' => 0, 'tax_rate' => 21, 'tax_base' => 100, 'tax_amount' => 21,
            'subtotal' => 100, 'total' => 121,
        ]));

        return $invoice;
    }

    /**
     * @return list<array{result: string, number: ?string}>
     */
    private function raceNumbering(array $first, array $second): array
    {
        $client = Client::factory()->create(['user_id' => $this->winery->id]);
        $directory = sys_get_temp_dir().'/numbering_'.bin2hex(random_bytes(8));
        mkdir($directory);
        $processes = $pipes = [];

        foreach ([['one', 'two', $first], ['two', 'one', $second]] as [$name, $peer, $spec]) {
            file_put_contents("$directory/$name.json", json_encode($spec + [
                'name' => $name, 'peer' => $peer, 'user' => $this->winery->id, 'client' => $client->id, 'wait' => 3,
            ]));
            $processes[$name] = proc_open(
                [PHP_BINARY, __DIR__.'/numbering_worker.php', base_path(), "$directory/$name.json"],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$name]
            );
        }

        $outputs = [];
        foreach ($processes as $name => $process) {
            $outputs[$name] = stream_get_contents($pipes[$name][1]).stream_get_contents($pipes[$name][2]);
            proc_close($process);
        }

        array_map('unlink', glob("$directory/*"));
        rmdir($directory);

        $results = [];
        foreach ($outputs as $name => $output) {
            $decoded = json_decode(trim($output), true);
            $this->assertIsArray($decoded, "Worker $name failed: ".substr($output, 0, 600));
            $this->assertTrue($decoded['reached'] || $decoded['result'] === 'duplicate', "Worker $name never reached its barrier ({$decoded['result']}).");
            $results[] = $decoded;
        }

        if (getenv('CONCURRENCY_VERBOSE')) {
            fwrite(STDERR, "\n{$this->name()}: ".json_encode($results));
        }

        return $results;
    }
}
