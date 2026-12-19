<?php

[, $repo, $specFile] = $argv;
$spec = json_decode(file_get_contents($specFile), true);

require $repo.'/vendor/autoload.php';
$app = require $repo.'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Invoice;
use App\Models\InvoicingSetting;
use App\Services\InvoiceService;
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
$peerArrived = false;
$waitedMs = 0;

DB::listen(function ($query) use ($spec, $directory, &$reached, &$peerArrived, &$waitedMs) {
    if ($reached || ! preg_match('#'.$spec['barrier'].'#i', $query->sql)) {
        return;
    }
    $reached = true;
    touch("$directory/ready_{$spec['name']}");
    $start = microtime(true);
    while (! file_exists("$directory/ready_{$spec['peer']}") && microtime(true) - $start < $spec['wait']) {
        usleep(20000);
    }
    $peerArrived = file_exists("$directory/ready_{$spec['peer']}");
    $waitedMs = (int) round((microtime(true) - $start) * 1000);
});

$number = null;
$logged = [];

Log::listen(function ($message) use (&$logged) {
    if ($message->level === 'error') {
        $logged[] = $message->message.' '.($message->context['error'] ?? '');
    }
});

try {
    $number = match ($spec['action']) {
        'sequence' => DB::transaction(function () use ($spec) {
            $generated = app(InvoiceService::class)->generateSequentialNumber($spec['user'], 'harvest_sale_seq', 'HS-', 'VEN-');
            Invoice::factory()->create(['user_id' => $spec['user'], 'client_id' => $spec['client'], 'invoice_number' => $generated['number']]);

            return $generated['number'];
        }),
        'settings' => DB::transaction(function () use ($spec) {
            $code = InvoicingSetting::getOrCreateForUser($spec['user'])->generateAndIncrementInvoiceCode();
            Invoice::factory()->create(['user_id' => $spec['user'], 'client_id' => $spec['client'], 'invoice_number' => $code]);

            return $code;
        }),
        'rectify' => (function () use ($spec) {
            $screen = new App\Livewire\Viticulturist\Invoices\Index;
            $screen->correctiveId = $spec['invoice'];
            $screen->correctiveDate = $spec['date'];
            $screen->confirmCorrective();

            return null;
        })(),
        'emit_index' => (function () use ($spec) {
            $screen = new App\Livewire\Viticulturist\Invoices\Index;
            $screen->emitirInvoiceId = $spec['invoice'];
            $screen->emitirDate = $spec['date'];
            $screen->confirmEmitir();

            return null;
        })(),
        'emit_winery' => (function () use ($spec) {
            $screen = new App\Livewire\Winery\Billing\ProductSale\Index;
            $screen->emitirId = $spec['invoice'];
            $screen->emitirDate = $spec['date'];
            $screen->confirmEmitir();

            return null;
        })(),
        'emit_producer' => (function () use ($spec) {
            $screen = new App\Livewire\Producer\Invoices\Edit;
            $screen->mount($spec['invoice']);
            $screen->invoice_date_modal = $spec['date'];
            $screen->markAsSent();

            return null;
        })(),
        'deliver_producer' => (function () use ($spec) {
            $screen = new App\Livewire\Producer\Invoices\Edit;
            $screen->mount($spec['invoice']);
            $screen->pendingDeliveryStatus = $spec['status'];
            $screen->confirmDeliveryStatus();

            return null;
        })(),
        'deliver_winery' => (function () use ($spec) {
            $screen = new App\Livewire\Winery\Billing\ProductSale\Edit;
            $screen->boot(app(InvoiceService::class));
            $screen->mount($spec['invoice']);
            $screen->pendingDeliveryStatus = $spec['status'];
            $screen->confirmDeliveryStatus();

            return null;
        })(),
        'probe_range' => DB::transaction(function () use ($spec) {
            DB::select('select id from invoices where id = ? for update', [$spec['invoice']]);
            DB::select('select count(*) as aggregate from invoices where user_id = ? and corrective = ? and year(invoice_date) = ? for update', [$spec['user'], 1, 2026]);

            return null;
        }),
        'probe_counter' => DB::transaction(function () use ($spec) {
            DB::select('select id from invoices where id = ? for update', [$spec['invoice']]);
            DB::select('select id from invoicing_settings where user_id = ? for update', [$spec['user']]);
            DB::update('update invoicing_settings set invoice_counter = invoice_counter + 1 where user_id = ?', [$spec['user']]);

            return null;
        }),
        'rectify_winery' => (function () use ($spec) {
            $screen = new App\Livewire\Winery\Billing\ProductSale\Index;
            $screen->correctiveId = $spec['invoice'];
            $screen->correctiveDate = $spec['date'];
            $screen->confirmCorrective();

            return null;
        })(),
        'allocate' => DB::transaction(function () use ($spec) {
            $allocated = app(App\Services\DocumentNumberAllocator::class)->next($spec['user'], 'R-', 2026);
            Invoice::factory()->create(['user_id' => $spec['user'], 'client_id' => $spec['client'], 'invoice_number' => $allocated]);

            return $allocated;
        }),
        'fixed' => DB::transaction(function () use ($spec) {
            Invoice::factory()->create(['user_id' => $spec['user'], 'client_id' => $spec['client'], 'invoice_number' => $spec['number']]);

            return $spec['number'];
        }),
    };
    $result = 'ok';
} catch (Throwable $e) {
    $result = str_contains($e->getMessage(), 'Duplicate entry') ? 'duplicate' : class_basename($e).': '.substr($e->getMessage(), 0, 160);
}

if ($result === 'ok' && $logged) {
    $result = 'logged: '.substr($logged[0], 0, 200);
}

echo json_encode(['result' => $result, 'number' => $number, 'reached' => $reached, 'peer_arrived' => $peerArrived, 'waited_ms' => $waitedMs]);
