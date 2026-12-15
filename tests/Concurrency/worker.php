<?php

/**
 * Runs one business operation on its own connection. Usage: php worker.php <repo> <spec.json>
 */
[, $repo, $specFile] = $argv;
$spec = json_decode(file_get_contents($specFile), true);

require $repo.'/vendor/autoload.php';
$app = require $repo.'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Exceptions\StockConcurrencyException;
use App\Models\Harvest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

if (! str_ends_with((string) config('database.connections.mariadb.database'), '_concurrency')) {
    fwrite(STDERR, 'Refusing to run on a shared database');
    exit(2);
}

Auth::loginUsingId($spec['user']);
$directory = dirname($specFile);
$reached = false;
$logged = [];

DB::listen(function ($query) use ($spec, $directory, &$reached) {
    if ($reached || ! preg_match('#'.$spec['barrier'].'#', $query->sql)) {
        return;
    }
    $reached = true;
    touch("$directory/ready_{$spec['name']}");
    $start = microtime(true);
    while (! file_exists("$directory/ready_{$spec['peer']}") && microtime(true) - $start < $spec['wait']) {
        usleep(20000);
    }
    usleep($spec['delay'] * 1000);
});

Log::listen(function ($message) use (&$logged) {
    if ($message->level === 'error') {
        $logged[] = $message->message.' '.($message->context['error'] ?? '');
    }
});

function concurrencyCode(string $message): ?string
{
    return match (true) {
        (bool) preg_match('/\b1213\b|Deadlock found/', $message) => '1213',
        (bool) preg_match('/\b1205\b|Lock wait timeout/', $message) => '1205',
        default => null,
    };
}

function classify(Throwable $e): string
{
    if ($e instanceof StockConcurrencyException) {
        $code = concurrencyCode((string) $e->getPrevious()?->getMessage());

        return $code ? "controlled-$code" : 'stale';
    }

    return concurrencyCode($e->getMessage()) ?? class_basename($e).': '.substr($e->getMessage(), 0, 160);
}

$invoice = isset($spec['invoice']) ? Invoice::findOrFail($spec['invoice']) : null;

$move = function () use ($spec) {
    $harvest = Harvest::with('plotPlanting')->findOrFail($spec['harvest']);
    DB::transaction(fn () => $harvest->update(['container_id' => $spec['to']]));
};

$addLine = fn () => InvoiceItem::create([
    'invoice_id' => $invoice->id, 'harvest_id' => $spec['harvest'], 'name' => 'line', 'concept_type' => 'harvest',
    'quantity' => $spec['quantity'], 'unit_price' => 1, 'discount_percentage' => 0, 'tax_rate' => 0,
]);

try {
    match ($spec['action']) {
        'move' => $move(),
        'deliver' => app(App\Services\ContainerStockService::class)->withInvoiceLocked(
            $invoice,
            fn () => $invoice->update(['delivery_status' => 'delivered'])
        ),
        'deliver_after_read' => DB::transaction(function () use ($invoice) {
            $invoice->load('items.harvest');
            $invoice->update(['delivery_status' => 'delivered']);
        }),
        'screen_deliver' => (new App\Livewire\Viticulturist\Billing\HarvestSale\Index)->markDelivered($invoice->id),
        'screen_cancel' => (new App\Livewire\Viticulturist\Billing\HarvestSale\Index)->cancel($invoice->id),
        'cancel' => app(App\Services\ContainerStockService::class)->withInvoiceLocked(
            $invoice,
            fn () => $invoice->update(['status' => 'cancelled'])
        ),
        'delete' => app(App\Services\ContainerStockService::class)->withInvoiceLocked($invoice, fn () => $invoice->delete()),
        'add_line' => app(App\Services\ContainerStockService::class)->withInvoiceLocked($invoice, $addLine, [$spec['harvest']]),
        'delete_line' => app(App\Services\ContainerStockService::class)->withInvoiceLocked(
            $invoice,
            fn () => $invoice->items()->where('harvest_id', $spec['harvest'])->get()->each->delete()
        ),
        'delete_line_after_read' => DB::transaction(
            fn () => $invoice->items()->where('harvest_id', $spec['harvest'])->get()->each->delete()
        ),
        'receive' => DB::transaction(fn () => Harvest::create($spec['attributes'])),
        'create_sale' => (function () use ($spec) {
            $component = new App\Livewire\Viticulturist\Billing\HarvestSale\Create;
            $component->boot(app(App\Services\InvoiceService::class));
            $component->invoice_date = $component->delivery_date = '2026-10-01';
            $component->buyer_name = 'Buyer';
            $component->destination_type = 'other';
            $component->lines = array_map(fn (array $line) => [
                'harvest_id' => $line[0], 'quantity' => $line[1], 'unit_price' => 1, 'tax_rate' => 0, 'description' => '',
            ], $spec['lines']);
            $component->save();
        })(),
        'delete_activity' => (function () use ($spec) {
            $activity = App\Models\AgriculturalActivity::findOrFail($spec['activity']);
            DB::transaction(fn () => $activity->delete());
        })(),
        'opposite_order' => DB::transaction(function () use ($spec) {
            DB::table('containers')->where('capacity', 1)->update(['used_capacity' => 0.5]);
            DB::table('containers')->where('id', $spec['to'])->lockForUpdate()->first();
            DB::table('users')->where('id', $spec['user'])->value('id');
            DB::table('harvests')->where('id', $spec['harvest'])->lockForUpdate()->first();
        }),
    };
    $result = 'ok';
} catch (Throwable $e) {
    $result = classify($e);
}

if ($result === 'ok' && $logged) {
    $code = concurrencyCode($logged[0]);
    $result = $code ? "swallowed-$code" : 'logged: '.substr($logged[0], 0, 160);
}

echo json_encode(['result' => $result, 'reached' => $reached]);
