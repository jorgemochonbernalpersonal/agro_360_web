<?php

namespace App\Livewire\Viticulturist\Billing\HarvestSale;

use App\Livewire\Concerns\WithHarvestSaleStock;
use App\Livewire\Concerns\WithInvoiceActions;
use App\Livewire\Viticulturist\AbstractIndex;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\MarketedHarvest;
use App\Services\ContainerStockService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use PDOException;

class Index extends AbstractIndex
{
    use WithHarvestSaleStock, WithInvoiceActions;

    public string $search = '';

    public string $buyerFilter = '';

    public string $paymentFilter = '';

    protected $queryString = [
        'search' => ['except' => ''],
        'buyerFilter' => ['except' => ''],
        'paymentFilter' => ['except' => ''],
    ];

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingBuyerFilter(): void
    {
        $this->resetPage();
    }

    public function updatingPaymentFilter(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = $this->buyerFilter = $this->paymentFilter = '';
        $this->resetPage();
    }

    // ── Actions ───────────────────────────────────────────────────────────────

    public function markDelivered(int $invoiceId): void
    {
        $invoice = $this->findInvoice($invoiceId);
        if (! $invoice) {
            return;
        }

        $this->runStockAction(
            $invoice,
            function (Invoice $invoice): void {
                $this->assertDeliverable($invoice);

                $lines = $this->harvestLines($invoice);
                foreach ($lines->groupBy('harvest_id') as $harvestId => $group) {
                    $this->assertReservedForSale((int) $harvestId, (float) $group->sum('quantity'));
                }

                $lines->each->update(['delivery_status' => 'delivered']);
                $invoice->update(['delivery_status' => 'delivered']);
            },
            __('Factura marcada como entregada.'),
            __('Error al marcar como entregada.')
        );
    }

    public function cancel(int $invoiceId): void
    {
        $invoice = $this->findInvoice($invoiceId);
        if (! $invoice) {
            return;
        }

        $this->runStockAction(
            $invoice,
            function (Invoice $invoice): void {
                $this->assertCancellable($invoice);

                $this->harvestLines($invoice)->each->update(['delivery_status' => 'cancelled']);

                // Release marketed_harvests
                MarketedHarvest::where('invoice_id', $invoice->id)
                    ->update(['invoice_id' => null]);

                $invoice->update(['status' => 'cancelled', 'delivery_status' => 'cancelled']);
            },
            __('Factura cancelada. Los kg quedan disponibles de nuevo.'),
            __('Error al cancelar la factura.')
        );
    }

    protected function filterDefaults(): array
    {
        return ['search' => '', 'buyerFilter' => '', 'paymentFilter' => ''];
    }

    protected function getEmailRecipient(Invoice $invoice): ?string
    {
        return $invoice->billing_email;
    }

    protected function markPaidSuccessMessage(): string
    {
        return __('Factura marcada como pagada.');
    }

    protected function sendEmailSuccessMessage(string $email): string
    {
        return "Factura enviada a {$email}.";
    }

    // ── Query ─────────────────────────────────────────────────────────────────

    protected function baseQuery(): Builder
    {
        return Invoice::where('user_id', Auth::id())
            ->where('invoice_type', 'harvest_sale');
    }

    protected function applyFilters(Builder $query): void
    {
        if ($this->search) {
            $term = '%'.mb_strtolower($this->search).'%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(IFNULL(invoice_number,\'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(IFNULL(delivery_note_code,\'\')) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(IFNULL(billing_company_name,\'\')) LIKE ?', [$term]);
            });
        }

        if ($this->buyerFilter) {
            $query->where('billing_company_name', $this->buyerFilter);
        }

        if ($this->paymentFilter) {
            match ($this->paymentFilter) {
                'unpaid' => $query->where('payment_status', 'unpaid'),
                'paid' => $query->where('payment_status', 'paid'),
                default => null,
            };
        }
    }

    protected function applyOrderBy(Builder $query): void
    {
        $query->orderByDesc('invoice_date')->orderByDesc('id');
    }

    protected function defaultOrderBy(): array
    {
        return ['invoice_date', 'desc'];
    }

    protected function perPage(): int
    {
        return 15;
    }

    protected function viewData(mixed $entries): array
    {
        $buyers = Invoice::where('user_id', Auth::id())
            ->where('invoice_type', 'harvest_sale')
            ->whereNotNull('billing_company_name')
            ->distinct()
            ->orderBy('billing_company_name')
            ->pluck('billing_company_name');

        return [
            'invoices' => $entries,
            'buyers' => $buyers,
        ];
    }

    /**
     * Los bloqueos se toman antes de cualquier escritura y el estado se revalida con ellos tomados.
     *
     * @param Closure(Invoice): void $action
     */
    private function runStockAction(Invoice $invoice, Closure $action, string $success, string $fallback): void
    {
        $inventory = app(ContainerStockService::class);

        try {
            $inventory->withInvoiceLocked($invoice, fn () => $action($invoice->refresh()));

            $this->toastSuccess($success);
        } catch (\Exception $e) {
            Log::error('Error en factura de vendimia: '.$e->getMessage(), ['invoice_id' => $invoice->id]);
            $isPublic = $e instanceof \RuntimeException && ! $e instanceof PDOException;
            $this->toastError($isPublic ? $e->getMessage() : $fallback);
        }
    }

    private function assertDeliverable(Invoice $invoice): void
    {
        if ($invoice->status === 'cancelled') {
            throw new \RuntimeException(__('No se puede marcar como entregada una factura cancelada.'));
        }
        if ($invoice->delivery_status === 'delivered') {
            throw new \RuntimeException(__('Esta factura ya está marcada como entregada.'));
        }
    }

    private function assertCancellable(Invoice $invoice): void
    {
        if ($invoice->status === 'cancelled') {
            throw new \RuntimeException(__('Esta factura ya está cancelada.'));
        }
        if ($invoice->payment_status === 'paid') {
            throw new \RuntimeException(__('No se puede cancelar una factura ya pagada.'));
        }
    }

    /** @return Collection<int, InvoiceItem> */
    private function harvestLines(Invoice $invoice): Collection
    {
        return $invoice->items()->whereNotNull('harvest_id')->where('quantity', '>', 0)->get();
    }

    // ── Helper ────────────────────────────────────────────────────────────────

    private function findInvoice(int $id, array $with = []): ?Invoice
    {
        return Invoice::where('user_id', Auth::id())
            ->where('invoice_type', 'harvest_sale')
            ->with($with)
            ->find($id);
    }
}
