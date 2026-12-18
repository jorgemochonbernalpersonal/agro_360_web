<?php

namespace Tests\Concurrency;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;

trait RacesNumbering
{
    private int $sequence = 0;

    protected function sentInvoiceWithLine(string $type = 'standard'): Invoice
    {
        $invoice = Invoice::factory()->create([
            'user_id' => $this->winery->id,
            'client_id' => Client::factory()->create(['user_id' => $this->winery->id])->id,
            'invoice_type' => $type,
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
    protected function raceNumbering(array $first, array $second): array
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
