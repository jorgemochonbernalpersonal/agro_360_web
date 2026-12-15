<?php

namespace App\Livewire\Viticulturist\Billing\HarvestSale;

use App\Livewire\Concerns\WithHarvestSaleFormRules;
use App\Livewire\Concerns\WithHarvestSaleStock;
use App\Livewire\Concerns\WithRoleAwareRedirect;
use App\Livewire\Concerns\WithToastNotifications;
use App\Models\Harvest;
use App\Models\HarvestStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\MarketedHarvest;
use App\Models\ViticulturistSetting;
use App\Services\ContainerStockService;
use App\Services\InvoiceService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

/**
 * @property-read bool $isLocked
 */
class Edit extends Component
{
    use WithHarvestSaleFormRules, WithHarvestSaleStock, WithRoleAwareRedirect, WithToastNotifications;

    public Invoice $invoice;

    public string $buyer_name = '';

    public string $buyer_rega_code = '';

    public string $destination_type = 'third_party';

    public string $transport_document = '';

    public string $vehicle_plate = '';

    public string $delivery_date = '';

    public string $invoice_date = '';

    public string $payment_type = '';

    public string $observations = '';

    /** @var array<int, array{harvest_id:int, quantity:string, unit_price:string, tax_rate:string, description:string}> */
    public array $lines = [];

    protected InvoiceService $invoiceService;

    protected ContainerStockService $stockService;

    public function boot(InvoiceService $invoiceService, ContainerStockService $stockService): void
    {
        $this->invoiceService = $invoiceService;
        $this->stockService = $stockService;
    }

    public function mount(int $id): void
    {
        $this->invoice = Invoice::where('user_id', Auth::id())
            ->where('invoice_type', 'harvest_sale')
            ->with(['items', 'items.marketedHarvest'])
            ->findOrFail($id);

        $this->invoice_date = $this->invoice->invoice_date?->format('Y-m-d') ?? '';
        $this->observations = $this->invoice->observations ?? '';
        $this->payment_type = $this->invoice->payment_type ?? '';

        // Load from first marketed harvest for buyer/regulatory fields
        $firstMh = MarketedHarvest::where('invoice_id', $this->invoice->id)->first();
        if ($firstMh) {
            $this->buyer_name = $firstMh->buyer_name ?? $this->invoice->billing_company_name ?? '';
            $this->buyer_rega_code = $firstMh->buyer_rega_code ?? '';
            $this->destination_type = $firstMh->destination_type ?? 'third_party';
            $this->transport_document = $firstMh->transport_document ?? '';
            $this->vehicle_plate = $firstMh->vehicle_plate ?? '';
            $this->delivery_date = $firstMh->delivery_date->format('Y-m-d');
        } else {
            $this->buyer_name = $this->invoice->billing_company_name ?? '';
            $this->delivery_date = now()->toDateString();
        }

        // Load lines from invoice items
        $this->lines = $this->invoice->items->map(function ($item) {
            return [
                'harvest_id' => $item->harvest_id,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'tax_rate' => (string) $item->tax_rate,
                'description' => $item->description ?? '',
            ];
        })->values()->toArray();
    }

    public function getIsLockedProperty(): bool
    {
        // Fiscal-sensitive: solo los borradores son libremente editables (ver
        // auditoría fix #8). El flujo web nunca mueve esta factura a 'sent', pero
        // la API móvil sí puede hacerlo — status !== 'draft' cierra ese hueco
        // además de las condiciones de pago/entrega ya existentes.
        return $this->invoice->status !== 'draft'
            || $this->invoice->payment_status === 'paid'
            || in_array($this->invoice->delivery_status, ['delivered', 'cancelled'], true);
    }

    // ── Harvest toggle ─────────────────────────────────────────────────────────

    public function toggleHarvest(int $harvestId): void
    {
        $existing = array_search($harvestId, array_column($this->lines, 'harvest_id'));

        if ($existing !== false) {
            array_splice($this->lines, $existing, 1);

            return;
        }

        $harvest = Harvest::whereHas('activity', fn ($q) => $q->where('viticulturist_id', Auth::id()))
            ->find($harvestId);
        if (! $harvest) {
            return;
        }

        $state = $this->getHarvestStockState($harvestId);
        $setting = ViticulturistSetting::forUser(Auth::id());

        $this->lines[] = [
            'harvest_id' => $harvestId,
            'quantity' => (string) round($state['available'], 3),
            'unit_price' => (string) ($harvest->price_per_kg ?? ''),
            'tax_rate' => (string) ($setting->default_irpf_rate ?? '0'),
            'description' => '',
        ];
    }

    public function removeLine(int $index): void
    {
        array_splice($this->lines, $index, 1);
    }

    // ── Save ───────────────────────────────────────────────────────────────────

    public function save()
    {
        if ($this->isLocked) {
            $this->toastError(__('Esta factura no se puede editar.'));

            return;
        }

        $this->validate();

        try {
            app(ContainerStockService::class)->withInvoiceLocked($this->invoice, function () {
                $this->invoice->refresh();
                if ($this->isLocked) {
                    throw new \RuntimeException(__('Esta factura no se puede editar.'));
                }

                // ── 1. Revert old stock reservations via ContainerStockService
                //    (misma cadena que usó InvoiceItemObserver al crear los items)
                $oldItems = InvoiceItem::where('invoice_id', $this->invoice->id)
                    ->with('harvest')
                    ->get();
                // isLocked ya descarta delivery_status='delivered', así que el stock
                // de estos items nunca está vendido: siempre viene de una reserva.
                foreach ($oldItems as $oldItem) {
                    if ($oldItem->harvest_id && $oldItem->quantity > 0 && $oldItem->harvest) {
                        $this->stockService->releaseFromInvoice(
                            $oldItem->harvest,
                            $oldItem,
                            'draft'
                        );
                    }
                }

                // ── 2. Clear old MarketedHarvests + items ───────────────────────
                MarketedHarvest::where('invoice_id', $this->invoice->id)->delete();
                $this->invoice->items()->delete();

                // ── 3. Validate ownership ───────────────────────────────────────
                foreach ($this->lines as $line) {
                    $this->invoiceService->validateViticulturistHarvestOwnership(
                        (int) $line['harvest_id'],
                        Auth::id()
                    );
                }

                // ── 4. Recalculate totals ───────────────────────────────────────
                $totals = $this->invoiceService->calculateIrpfTotals($this->lines);

                // ── 5. Update invoice header ────────────────────────────────────
                $this->invoice->update([
                    'invoice_date' => $this->invoice_date,
                    'billing_company_name' => $this->buyer_name,
                    'subtotal' => $totals['subtotal'],
                    'tax_base' => $totals['tax_base'],
                    'tax_amount' => $totals['tax_amount'],
                    'total_amount' => $totals['total'],
                    'payment_type' => $this->payment_type ?: null,
                    'observations' => $this->observations ?: null,
                ]);

                // ── 6. Re-create items + MarketedHarvests + reserve ────────────
                foreach ($this->lines as $line) {
                    $harvest = Harvest::find($line['harvest_id']);
                    $amounts = $this->invoiceService->calculateIrpfLine($line);
                    $qty = $amounts['quantity'];
                    $unitPrice = $amounts['unit_price'];

                    $description = $line['description'] ?: sprintf(
                        'Cosecha #%d — %s',
                        $harvest->id,
                        $harvest->harvest_start_date->format('d/m/Y')
                    );

                    $item = InvoiceItem::create([
                        'invoice_id' => $this->invoice->id,
                        'harvest_id' => $harvest->id,
                        'concept_type' => 'harvest',
                        'name' => $description,
                        'description' => $line['description'] ?: null,
                        'quantity' => $qty,
                        'unit_price' => $unitPrice,
                        'tax_rate' => $amounts['tax_rate'],
                        'subtotal' => $amounts['subtotal'],
                        'tax_base' => $amounts['tax_base'],
                        'tax_amount' => $amounts['tax_amount'],
                        'total' => $amounts['total'],
                        'delivery_status' => 'pending',
                    ]);

                    $mh = MarketedHarvest::create([
                        'harvest_id' => $harvest->id,
                        'campaign_id' => $harvest->activity?->campaign_id,
                        'viticulturist_id' => Auth::id(),
                        'delivery_date' => $this->delivery_date,
                        'quantity_kg' => $qty,
                        'destination_type' => $this->destination_type,
                        'buyer_name' => $this->buyer_name,
                        'buyer_rega_code' => $this->buyer_rega_code ?: null,
                        'transport_document' => $this->transport_document ?: null,
                        'vehicle_plate' => $this->vehicle_plate ?: null,
                        'price_per_kg' => $unitPrice,
                        'total_value' => round($qty * $unitPrice, 2),
                        'invoice_id' => $this->invoice->id,
                    ]);

                    $item->update(['marketed_harvest_id' => $mh->id]);
                }
            }, array_column($this->lines, 'harvest_id'));

            $this->toastSuccess(__('Factura actualizada correctamente.'));

            return $this->viticulturistRoleRedirect('invoices.harvest-sale.index');

        } catch (\Exception $e) {
            Log::error('Error al editar factura de vendimia: '.$e->getMessage(), [
                'invoice_id' => $this->invoice->id,
                'user_id' => Auth::id(),
            ]);
            $this->toastError($e instanceof \RuntimeException && ! $e instanceof \PDOException ? $e->getMessage() : __('Error al guardar los cambios.'));
        }
    }

    // ── Render ─────────────────────────────────────────────────────────────────

    public function render()
    {
        $viticulturistId = Auth::id();
        $selectedIds = array_column($this->lines, 'harvest_id');

        // Current invoice's harvest IDs — always available for re-selection
        $currentHarvestIds = $this->invoice->items->pluck('harvest_id')->filter()->toArray();

        $harvests = Harvest::whereHas(
            'activity', fn ($q) => $q->where('viticulturist_id', $viticulturistId)
        )
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
            })
            ->where(function ($q) {
                $q->whereNull('disqualified')->orWhere('disqualified', false);
            })
            ->with(['activity.campaign:id,name', 'activity.plotPlanting.grapeVariety:id,name'])
            ->get();

        $harvestIds = $harvests->pluck('id');

        // Latest stock row per harvest in a single query instead of one query per
        // harvest in a loop (was HarvestStock::where(...)->orderByDesc('id')->first() × N).
        $latestStockByHarvest = HarvestStock::whereIn('harvest_id', $harvestIds)
            ->whereIn('id', function ($q) use ($harvestIds) {
                $q->selectRaw('MAX(id)')
                    ->from('harvest_stocks')
                    ->whereIn('harvest_id', $harvestIds)
                    ->groupBy('harvest_id');
            })
            ->get()
            ->keyBy('harvest_id');

        $availableHarvests = $harvests
            ->map(function ($harvest) use ($currentHarvestIds, $latestStockByHarvest) {
                $latest = $latestStockByHarvest->get($harvest->id);

                $available = $latest
                    ? (float) $latest->available_qty
                    : (float) ($harvest->total_weight ?? 0);

                // Add back the currently reserved qty for this invoice's items
                if (in_array($harvest->id, $currentHarvestIds)) {
                    $alreadyReserved = $this->invoice->items
                        ->where('harvest_id', $harvest->id)
                        ->sum('quantity');
                    $available += (float) $alreadyReserved;
                }

                $harvest->available_qty = $available;
                $harvest->reserved_qty = $latest ? (float) $latest->reserved_qty : 0.0;
                $harvest->sold_qty = $latest ? (float) $latest->sold_qty : 0.0;

                return $harvest;
            })
            ->filter(fn ($h) => $h->available_qty > 0.001 || in_array($h->id, $currentHarvestIds))
            ->values();

        return view('livewire.viticulturist.billing.harvest-sale.edit', [
            'availableHarvests' => $availableHarvests,
            'selectedIds' => $selectedIds,
            'isLocked' => $this->isLocked,
        ])->layout('layouts.app');
    }
}
