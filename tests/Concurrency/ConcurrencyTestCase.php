<?php

namespace Tests\Concurrency;

use App\Models\Container;
use App\Models\ContainerCurrentState;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Tests\Traits\CreatesDeliveryScenario;

/**
 * Two real processes on two connections against a disposable MariaDB. See README.md.
 * It does not extend Tests\TestCase, whose guard only admits the shared test database.
 */
abstract class ConcurrencyTestCase extends BaseTestCase
{
    use CreatesDeliveryScenario;

    private const PEER_WAIT_SECONDS = 3;

    private static bool $migrated = false;

    protected function setUp(): void
    {
        if (! self::isIsolated((string) getenv('DB_DATABASE'))) {
            $this->markTestSkipped('Concurrency tests need a disposable database. See tests/Concurrency/README.md.');
        }

        parent::setUp();

        $this->assertTrue(self::isIsolated((string) config('database.connections.mariadb.database')), 'Refusing to run on a shared database.');

        if (! self::$migrated) {
            Artisan::call('migrate:fresh', ['--force' => true, '--seed' => true]);
            Artisan::call('db:seed', ['--class' => 'AbilitySeeder', '--force' => true]);
            self::$migrated = true;
        }

        User::whereIn('email', ['bodega@test.com'])->update(['email' => uniqid('', true).'@concurrency.test']);
        $this->setUpScenario();
        $this->actingAs($this->winery);
    }

    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public static function isIsolated(string $database): bool
    {
        return str_ends_with($database, '_concurrency');
    }

    protected function harvestIn(?Container $container, int $weight = 1000): Harvest
    {
        return $this->makeWineryReception(['container_id' => $container?->id, 'total_weight' => $weight]);
    }

    protected function tank(int $capacity = 10000): Container
    {
        return $this->makeContainer(['capacity' => $capacity]);
    }

    /** @param list<array{Harvest, int}> $lines */
    protected function invoice(array $lines, array $attributes = []): Invoice
    {
        $invoice = Invoice::factory()->create($attributes + [
            'user_id' => $this->winery->id,
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
        ]);

        foreach ($lines as [$harvest, $quantity]) {
            InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'harvest_id' => $harvest->id, 'quantity' => $quantity]);
        }

        return $invoice;
    }

    /**
     * Each side pauses on the first query matching its barrier until the peer reaches its own,
     * or until it is clear the peer is blocked.
     *
     * @param array{action: string, barrier: string, delay?: int} $first
     * @param array{action: string, barrier: string, delay?: int} $second
     *
     * @return array{0: string, 1: string}
     */
    protected function race(array $first, array $second): array
    {
        $directory = sys_get_temp_dir().'/race_'.bin2hex(random_bytes(8));
        mkdir($directory);
        $processes = $pipes = [];

        foreach ([['one', 'two', $first], ['two', 'one', $second]] as [$name, $peer, $spec]) {
            file_put_contents("$directory/$name.json", json_encode($spec + [
                'name' => $name,
                'peer' => $peer,
                'user' => $this->winery->id,
                'delay' => 0,
                'wait' => self::PEER_WAIT_SECONDS,
            ]));
            $processes[$name] = proc_open(
                [PHP_BINARY, __DIR__.'/worker.php', base_path(), "$directory/$name.json"],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$name]
            );
        }

        // Both workers must be gone before any assertion: an orphan would commit during a later test.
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
            $this->assertTrue($decoded['reached'], "Worker $name never reached its barrier ({$decoded['result']}).");
            $results[] = $decoded['result'];
        }

        if (getenv('CONCURRENCY_VERBOSE')) {
            fwrite(STDERR, "\n{$this->name()}: ".implode(' | ', $results));
        }

        return $results;
    }

    protected function ledger(Harvest $harvest): HarvestStock
    {
        return HarvestStock::where('harvest_id', $harvest->id)->orderByDesc('id')->firstOrFail();
    }

    /** Physical stock, reservation and sales of one harvest, and where it is. */
    protected function assertHarvest(Harvest $harvest, ?Container $container, float $physical, float $reserved = 0, float $sold = 0): void
    {
        $ledger = $this->ledger($harvest);
        $label = "harvest {$harvest->id}";

        $this->assertSame($container?->id, $harvest->fresh()->container_id, "$label container");
        $this->assertEquals($reserved, (float) $ledger->reserved_qty, "$label ledger reserved");
        $this->assertEquals($sold, (float) $ledger->sold_qty, "$label ledger sold");

        if ($container) {
            $state = ContainerCurrentState::where('container_id', $container->id)->where('harvest_id', $harvest->id)->firstOrFail();
            $this->assertEquals($physical, (float) $state->current_quantity, "$label physical");
            $this->assertEquals($reserved, (float) $state->reserved_qty, "$label state reserved");
        }
    }

    protected function assertUsed(float $expected, Container $container): void
    {
        $this->assertEquals($expected, (float) $container->fresh()->used_capacity, "container {$container->id} used capacity");
    }
}
