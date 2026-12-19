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

    protected function assertOverlapped(array $results): void
    {
        foreach ($results as $index => $result) {
            $this->assertTrue($result['peer_arrived'], "Worker {$index} waited {$result['waited_ms']} ms and its peer never arrived: the overlap was not proven.");
        }
    }

    /**
     * @return list<array{result: string, number: ?string, reached: bool, peer_arrived: bool, waited_ms: int}>
     */
    protected function raceNumbering(array ...$specs): array
    {
        $client = Client::factory()->create(['user_id' => $this->winery->id]);
        $directory = sys_get_temp_dir().'/numbering_'.bin2hex(random_bytes(8));
        mkdir($directory);
        $processes = $pipes = [];

        $names = array_slice(['one', 'two', 'three', 'four'], 0, count($specs));

        foreach ($specs as $index => $spec) {
            $name = $names[$index];
            $peer = $names[($index + 1) % count($names)];
            file_put_contents("$directory/$name.json", json_encode($spec + [
                'name' => $name, 'peer' => $peer, 'user' => $this->winery->id, 'client' => $client->id, 'wait' => 10,
            ]));
            $processes[$name] = proc_open(
                [PHP_BINARY, __DIR__.'/numbering_worker.php', base_path(), "$directory/$name.json"],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$name]
            );
        }

        $outputs = $exitCodes = [];
        foreach ($processes as $name => $process) {
            $outputs[$name] = stream_get_contents($pipes[$name][1]).stream_get_contents($pipes[$name][2]);
            $exitCodes[$name] = proc_close($process);
        }

        array_map('unlink', glob("$directory/*"));
        rmdir($directory);

        $results = [];
        foreach ($outputs as $name => $output) {
            $decoded = json_decode(trim($output), true);
            $this->assertSame(0, $exitCodes[$name], "Worker $name exited with {$exitCodes[$name]}: ".substr($output, 0, 600));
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
