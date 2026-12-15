<?php

namespace Tests\Traits;

use App\Livewire\Viticulturist\Billing\HarvestSale\Index;
use App\Models\Container;
use App\Models\Harvest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Synthetic scenarios for the historical stock audit (AUD-STOCK-01).
 *
 * Reservations and legitimate deliveries go through today's services. The
 * pre-fix delivery (commit 6cd6d5a1, before 909952c0) is written row by row with
 * the exact shapes captured by running that code on an isolated copy.
 */
trait BuildsLegacySaleFootprints
{
    use CreatesDeliveryScenario;

    protected User $seller;

    protected Container $container;

    private int $tick = 0;

    protected function setUpAuditScenario(): void
    {
        $this->setUpScenario();
        $this->seller = User::factory()->create(['role' => User::ROLE_VITICULTURIST]);
        $this->container = $this->makeContainer();
        $this->actingAs($this->seller);
    }

    protected function auditHarvest(int $kg = 1000, ?Container $container = null): Harvest
    {
        return $this->makeWineryReception(['container_id' => ($container ?? $this->container)->id, 'total_weight' => $kg]);
    }

    /** @param list<array{Harvest, int}> $lines */
    protected function saleInvoice(array $lines, ?User $seller = null): Invoice
    {
        $invoice = Invoice::factory()->create([
            'user_id' => ($seller ?? $this->seller)->id,
            'invoice_type' => 'harvest_sale',
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
        ]);
        foreach ($lines as [$harvest, $quantity]) {
            InvoiceItem::factory()->create(['invoice_id' => $invoice->id, 'harvest_id' => $harvest->id, 'quantity' => $quantity]);
        }

        return $invoice;
    }

    /** Delivery with today's code: one sale per line. */
    protected function deliverNow(Invoice $invoice): void
    {
        Livewire::test(Index::class)->call('markDelivered', $invoice->id);
    }

    /** Delivery as the code did before commit 909952c0: screen row first, observer row second when reserved allows. */
    protected function deliverLegacy(Invoice $invoice, bool $observerRuns = true): void
    {
        $items = InvoiceItem::where('invoice_id', $invoice->id)->whereNotNull('harvest_id')->orderBy('id')->get();
        foreach ($items as $item) {
            $this->legacyLedgerRow($item->harvest_id, $item, 'screen', $invoice);
        }
        if ($observerRuns) {
            foreach ($items as $item) {
                $this->legacyObserverSale($item, $invoice);
            }
        }
        DB::table('invoices')->where('id', $invoice->id)->update(['delivery_status' => 'delivered']);
        DB::table('invoice_items')->where('invoice_id', $invoice->id)->update(['delivery_status' => 'delivered']);
    }

    protected function latestLedger(int $harvestId): object
    {
        return DB::table('harvest_stocks')->where('harvest_id', $harvestId)->orderByDesc('id')->firstOrFail();
    }

    /** Strictly increasing timestamps so "later" activity is unambiguous. */
    protected function stamp(): string
    {
        return now()->startOfSecond()->addSeconds(++$this->tick)->toDateTimeString();
    }

    /** @return array<string, mixed> */
    protected function runAudit(array $options): array
    {
        $code = Artisan::call('inventory:audit-historical-stock', $options + ['--format' => 'json']);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> */
    protected function findingsFor(array $report, ?int $invoiceId = null): array
    {
        return array_values(array_filter($report['findings'], fn ($f) => $invoiceId === null || $f['invoice_id'] === $invoiceId));
    }

    private function legacyObserverSale(InvoiceItem $item, Invoice $invoice): void
    {
        $latest = $this->latestLedger($item->harvest_id);
        if ((float) $latest->reserved_qty < (float) $item->quantity) {
            return;
        }
        $this->legacyLedgerRow($item->harvest_id, $item, 'observer', $invoice);
        $harvest = Harvest::findOrFail($item->harvest_id);
        DB::table('container_current_states')->where('container_id', $harvest->container_id)->where('harvest_id', $harvest->id)
            ->update(['current_quantity' => DB::raw('current_quantity - '.(float) $item->quantity)]);
        DB::table('containers')->where('id', $harvest->container_id)->update(['used_capacity' => DB::raw('used_capacity - '.(float) $item->quantity)]);
        DB::table('container_histories')->insert([
            'container_id' => $harvest->container_id, 'harvest_id' => $harvest->id, 'operation_type' => 'sale',
            'quantity' => -(float) $item->quantity, 'start_date' => now(), 'created_at' => $this->stamp(), 'updated_at' => $this->stamp(),
        ]);
    }

    private function legacyLedgerRow(int $harvestId, InvoiceItem $item, string $kind, Invoice $invoice): void
    {
        $latest = $this->latestLedger($harvestId);
        $screen = $kind === 'screen';
        DB::table('harvest_stocks')->insert([
            'harvest_id' => $harvestId,
            'container_id' => $screen ? null : Harvest::findOrFail($harvestId)->container_id,
            'user_id' => $screen ? null : $this->seller->id,
            'invoice_item_id' => $screen ? null : $item->id,
            'movement_type' => 'sale',
            'quantity_change' => 0,
            'quantity_after' => $latest->quantity_after,
            'available_qty' => $latest->available_qty,
            'reserved_qty' => (float) $latest->reserved_qty - (float) $item->quantity,
            'sold_qty' => (float) $latest->sold_qty + (float) $item->quantity,
            'gifted_qty' => $latest->gifted_qty,
            'lost_qty' => $latest->lost_qty,
            'notes' => $screen ? "Entregado en factura #{$invoice->id}" : "Venta confirmada - Factura #{$invoice->invoice_number} aprobada",
            'reference_number' => $screen ? (string) $invoice->id : $invoice->invoice_number,
            'created_at' => $this->stamp(),
            'updated_at' => $this->stamp(),
        ]);
    }
}
