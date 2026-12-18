<?php

namespace App\Livewire\Winery\Billing\ProductSale;

use App\Livewire\Concerns\WithProductSaleFormRules;
use App\Livewire\Concerns\WithRoleAwareRedirect;
use App\Livewire\Concerns\WithToastNotifications;
use App\Models\Client;
use App\Models\InvoicingSetting;
use App\Models\ProductLot;
use App\Models\Tax;
use App\Services\Billing\BillingEngineSelector;
use App\Services\InvoiceService;
use App\Services\ProductSaleService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

class Create extends Component
{
    use WithProductSaleFormRules, WithRoleAwareRedirect, WithToastNotifications;

    public string $client_id = '';

    public string $client_address_id = '';

    public string $order_date = '';

    public string $delivery_note_date = '';

    public string $observations = '';

    public string $observations_invoice = '';

    public string $payment_type = '';

    public string $delivery_note_code = '';

    public bool $is_gift = false;

    public array $items = [];

    public string $selectedLotId = '';

    public $availableTaxes = [];

    public $availableAddresses = [];

    protected InvoiceService $invoiceService;

    protected string $defaultTaxId = '';

    public function boot(InvoiceService $invoiceService): void
    {
        $this->invoiceService = $invoiceService;
    }

    public function mount(): void
    {
        $this->order_date = now()->toDateString();
        $this->delivery_note_date = now()->toDateString();

        $user = Auth::user();
        $this->availableTaxes = $user->taxes()->orderByPivot('order')->get();
        if ($this->availableTaxes->isEmpty()) {
            $this->availableTaxes = Tax::active()->orderBy('rate')->get();
        }

        $defaultTax = $user->defaultTax()->first() ?? $this->availableTaxes->first();
        $this->defaultTaxId = (string) ($defaultTax->id ?? '');

        $settings = InvoicingSetting::getOrCreateForUser(Auth::id());
        $this->delivery_note_code = $settings->getDeliveryNotePreview();
    }

    public function updatedClientId(string $value): void
    {
        if ($value) {
            $client = Client::where('user_id', Auth::id())->with(['addresses.municipality', 'addresses.province'])->find($value);
            if ($client) {
                $this->availableAddresses = $client->addresses;
                $primary = $client->addresses->firstWhere('is_default', true) ?? $client->addresses->first();
                $this->client_address_id = $primary ? (string) $primary->id : '';
            } else {
                $this->availableAddresses = collect();
                $this->client_address_id = '';
            }
        } else {
            $this->availableAddresses = collect();
            $this->client_address_id = '';
        }
    }

    // ── Computed totals ───────────────────────────────────────────────────────

    // El subtotal de venta de producto es el bruto (antes de descuentos), por convención.
    public function getSubtotalProperty(): float
    {
        return (float) $this->vatTotals()['gross_subtotal'];
    }

    public function getDiscountAmountProperty(): float
    {
        return (float) $this->vatTotals()['discount_amount'];
    }

    public function getTaxAmountProperty(): float
    {
        return (float) $this->vatTotals()['tax_amount'];
    }

    public function getTotalAmountProperty(): float
    {
        return (float) $this->vatTotals()['total'];
    }

    // ── Añadir producto desde selector ───────────────────────────────────────

    public function addProductToInvoice(): void
    {
        if (! $this->selectedLotId) {
            return;
        }

        $lot = ProductLot::where('user_id', Auth::id())->find($this->selectedLotId);

        if (! $lot) {
            $this->toastError(__('Lote no encontrado.'));

            return;
        }

        if ((float) $lot->available_quantity <= 0) {
            $this->toastError(__('Este lote no tiene stock disponible para facturar.'));

            return;
        }

        foreach ($this->items as $item) {
            if (isset($item['wine_lot_id']) && (int) $item['wine_lot_id'] === $lot->id) {
                $this->toastError(__('Este lote ya está en la factura.'));

                return;
            }
        }

        $this->items[] = [
            'wine_lot_id' => $lot->id,
            'name' => $lot->name.($lot->vintage ? " ({$lot->vintage})" : ''),
            'description' => '',
            'sku' => $lot->sku ?? '',
            'quantity' => 1,
            'available_qty' => (float) $lot->available_quantity,
            'unit_price' => $lot->price_per_unit ? (float) $lot->price_per_unit : 0,
            'discount_percentage' => 0,
            'tax_id' => $this->defaultTaxId ?: null,
            'concept_type' => 'wine',
        ];

        $this->selectedLotId = '';
        $this->toastSuccess(__('Producto añadido al albarán.'));
    }

    // ── Añadir concepto manual ────────────────────────────────────────────────

    public function addItem(): void
    {
        $this->items[] = [
            'wine_lot_id' => null,
            'name' => '',
            'description' => '',
            'sku' => '',
            'quantity' => 1,
            'available_qty' => null,
            'unit_price' => 0,
            'discount_percentage' => 0,
            'tax_id' => $this->defaultTaxId ?: null,
            'concept_type' => 'other',
        ];
    }

    public function removeItem(int $index): void
    {
        unset($this->items[$index]);
        $this->items = array_values($this->items);
    }

    // ── Save ──────────────────────────────────────────────────────────────────

    public function save()
    {
        $this->validate();

        $client = Client::where('user_id', Auth::id())->findOrFail($this->client_id);
        $taxRates = $this->availableTaxes->keyBy('id');

        try {
            $invoice = app(ProductSaleService::class)->createSaleInvoice(
                Auth::id(),
                $client,
                [
                    'client_address_id' => $this->client_address_id ?: null,
                    'delivery_note_date' => $this->delivery_note_date ?: null,
                    'order_date' => $this->order_date,
                    'invoice_date' => null,
                    'payment_type' => $this->payment_type ?: null,
                    'observations' => $this->observations ?: null,
                    'observations_invoice' => $this->observations_invoice ?: null,
                ],
                $this->items,
                $taxRates,
                $this->is_gift,
            );

            $this->toastSuccess("Albarán {$invoice->delivery_note_code} creado. Emítelo para generar el número de factura.");

            return $this->roleRedirect('invoices.products.index');

        } catch (\Exception $e) {
            Log::error('Error al crear factura de productos: '.$e->getMessage(), [
                'user_id' => Auth::id(),
                'exception' => $e,
            ]);
            $this->toastError($e instanceof \RuntimeException ? $e->getMessage() : __('Error al crear la factura. Inténtalo de nuevo.'));
        }
    }

    public function render()
    {
        $clients = Client::where('user_id', Auth::id())->where('active', true)->orderBy('first_name')->orderBy('company_name')->get();
        $productLots = ProductLot::where('user_id', Auth::id())->where('archived', false)
            ->where('available_quantity', '>', 0)
            ->orderByDesc('vintage')->orderBy('name')->get();

        return view('livewire.winery.billing.products.create', [
            'clients' => $clients,
            'wineLots' => $productLots,
            'availableTaxes' => $this->availableTaxes,
        ])->layout('layouts.app');
    }

    // ── Validation ────────────────────────────────────────────────────────────

    protected function rules(): array
    {
        return array_merge($this->productSaleBaseRules(flow: BillingEngineSelector::PRODUCT_SALE), [
            'client_address_id' => [
                'required',
                function ($attribute, $value, $fail) {
                    if ($value && $this->client_id && ! \App\Models\ClientAddress::where('id', $value)->where('client_id', $this->client_id)->exists()) {
                        $fail(__('La dirección seleccionada no pertenece al cliente.'));
                    }
                },
            ],
            'order_date' => 'required|date',
            'delivery_note_date' => 'nullable|date',
            'delivery_note_code' => 'required|string|max:255',
        ]);
    }

    protected function validationAttributes(): array
    {
        $attrs = [
            'client_id' => 'cliente',
            'order_date' => 'fecha de pedido',
            'delivery_note_date' => 'fecha de albarán',
        ];
        foreach ($this->items as $i => $_) {
            $attrs["items.{$i}.name"] = 'concepto';
            $attrs["items.{$i}.quantity"] = 'cantidad';
            $attrs["items.{$i}.unit_price"] = 'precio unitario';
        }

        return $attrs;
    }

    /**
     * Totales VAT en vivo para la UI. Misma fuente de verdad que save()
     * (InvoiceService::calculateVatTotals), de modo que el total mostrado no puede
     * diverger del total persistido.
     */
    private function vatTotals(): array
    {
        return $this->invoiceService->calculateVatTotalsForDisplay(
            $this->items,
            $this->availableTaxes->keyBy('id'),
            BillingEngineSelector::PRODUCT_SALE,
        );
    }
}
