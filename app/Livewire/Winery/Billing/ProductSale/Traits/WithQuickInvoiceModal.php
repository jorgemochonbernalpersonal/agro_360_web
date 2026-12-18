<?php

namespace App\Livewire\Winery\Billing\ProductSale\Traits;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoicingSetting;
use App\Models\ProductLot;
use App\Models\Tax;
use App\Services\Billing\BillingEngineSelector;
use App\Services\Billing\EconomicInputException;
use App\Services\InvoiceService;
use App\Services\ProductStockService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

trait WithQuickInvoiceModal
{
    public bool $quickModal = false;

    public string $quickClientId = '';

    public string $quickClientAddressId = '';

    public string $quickLotId = '';

    public string $quickConceptName = '';

    public string $quickQty = '';

    public string $quickPrice = '';

    public string $quickTaxId = '';

    public string $quickPaymentType = '';

    public array $quickAvailableAddresses = [];

    public float $quickAvailableQty = 0;

    public function openQuickModal(): void
    {
        $this->resetQuickModal();
        $user = Auth::user();
        $taxes = $user->taxes()->orderByPivot('order')->get();
        if ($taxes->isEmpty()) {
            $taxes = Tax::active()->orderBy('rate')->get();
        }
        $default = $user->defaultTax()->first() ?? $taxes->first();
        $this->quickTaxId = (string) ($default->id ?? '');
        $this->quickModal = true;
    }

    public function closeQuickModal(): void
    {
        $this->quickModal = false;
        $this->resetQuickModal();
        $this->resetValidation();
    }

    public function updatedQuickClientId(string $value): void
    {
        if ($value) {
            $client = Client::with('addresses')->find($value);
            $this->quickAvailableAddresses = ($client->addresses ?? collect())->all();
            $primary = $client?->addresses->firstWhere('is_default', true) ?? $client?->addresses->first();
            $this->quickClientAddressId = $primary ? (string) $primary->id : '';
        } else {
            $this->quickAvailableAddresses = [];
            $this->quickClientAddressId = '';
        }
    }

    public function updatedQuickLotId(string $value): void
    {
        if ($value) {
            $lot = ProductLot::where('user_id', Auth::id())->find($value);
            if ($lot) {
                $this->quickConceptName = $lot->name.($lot->vintage ? " ({$lot->vintage})" : '');
                $this->quickPrice = (string) ($lot->price_per_unit ?? 0);
                $this->quickAvailableQty = (float) $lot->available_quantity;
            }
        }
    }

    public function confirmQuick(): void
    {
        $this->validate(
            [
                'quickClientId' => 'required|exists:clients,id',
                'quickClientAddressId' => 'required|exists:client_addresses,id',
                'quickLotId' => 'required|exists:wine_lots,id',
                'quickConceptName' => 'required|string|max:255',
                'quickQty' => 'required|numeric|min:0.001',
                'quickPrice' => 'required|numeric|min:0',
                'quickTaxId' => 'nullable|exists:taxes,id',
                'quickPaymentType' => 'nullable|in:cash,transfer,check,other',
            ],
            [
                'quickClientId.required' => __('Selecciona un cliente.'),
                'quickClientAddressId.required' => __('Selecciona una dirección.'),
                'quickLotId.required' => __('Selecciona un lote de producto.'),
                'quickConceptName.required' => __('El concepto es obligatorio.'),
                'quickQty.required' => __('La cantidad es obligatoria.'),
                'quickPrice.required' => __('El precio es obligatorio.'),
            ]
        );

        $client = Client::where('user_id', Auth::id())->findOrFail($this->quickClientId);
        $taxes = Auth::user()->taxes()->get()->keyBy('id');
        if ($taxes->isEmpty()) {
            $taxes = Tax::active()->get()->keyBy('id');
        }

        $invoiceService = app(InvoiceService::class);
        $engine = $invoiceService->engineSelected(BillingEngineSelector::PRODUCT_SALE);
        $qty = $engine ? trim((string) $this->quickQty) : (float) $this->quickQty;
        $price = $engine ? trim((string) $this->quickPrice) : (float) $this->quickPrice;
        $tax = $this->quickTaxId ? ($taxes[$this->quickTaxId] ?? null) : null;

        try {
            $vatLine = $invoiceService->calculateVatLine([
                'quantity' => $qty,
                'unit_price' => $price,
                'discount_percentage' => 0,
            ], $tax, BillingEngineSelector::PRODUCT_SALE);
        } catch (EconomicInputException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $subtotal = $vatLine['subtotal'];
        $taxAmt = $vatLine['tax_amount'];
        $total = $vatLine['total'];

        try {
            DB::transaction(function () use ($client, $tax, $qty, $vatLine, $subtotal, $taxAmt, $total, $invoiceService) {
                $settings = InvoicingSetting::getOrCreateForUser(Auth::id());
                $noteCode = $settings->generateAndIncrementDeliveryNoteCode();

                $invoice = Invoice::create([
                    'user_id' => Auth::id(),
                    'client_id' => $client->id,
                    'client_address_id' => $this->quickClientAddressId ?: null,
                    'invoice_type' => 'wine_sale',
                    'delivery_note_code' => $noteCode,
                    'delivery_note_date' => now()->toDateString(),
                    'invoice_date' => now()->toDateString(),
                    'delivery_status' => 'pending',
                    'status' => 'draft',
                    'payment_status' => 'unpaid',
                    'payment_type' => $this->quickPaymentType ?: null,
                    'billing_first_name' => $client->first_name,
                    'billing_last_name' => $client->last_name,
                    'billing_company_name' => $client->company_name,
                    'billing_email' => $client->email,
                    'billing_phone' => $client->phone,
                    'subtotal' => $subtotal,
                    'discount_amount' => 0,
                    'tax_base' => $vatLine['tax_base'],
                    'tax_amount' => $taxAmt,
                    'total_amount' => $total,
                ]);

                $lot = ProductLot::where('user_id', Auth::id())->lockForUpdate()->findOrFail($this->quickLotId);
                $createdItem = $invoiceService->persistLine($invoice, [
                    'wine_lot_id' => $lot->id,
                    'concept_type' => 'wine',
                    'name' => $this->quickConceptName,
                    'quantity' => $vatLine['quantity'],
                    'unit_price' => $vatLine['unit_price'],
                    'discount_percentage' => 0,
                    'discount_amount' => 0,
                    'tax_id' => $tax?->id,
                    'tax_name' => $tax?->name,
                    'tax_rate' => $vatLine['tax_rate'],
                    'subtotal' => $subtotal,
                    'tax_base' => $vatLine['tax_base'],
                    'tax_amount' => $taxAmt,
                    'total' => $total,
                ], BillingEngineSelector::PRODUCT_SALE);

                ProductStockService::moveOnCreate($invoice, $createdItem, $lot, (float) $qty);
            });

            $this->closeQuickModal();
            $this->toastSuccess(__('Albarán rápido creado correctamente.'));

        } catch (\Exception $e) {
            Log::error('Error al crear albarán rápido: '.$e->getMessage(), ['user_id' => Auth::id()]);
            $this->toastError($e instanceof \RuntimeException ? $e->getMessage() : __('Error al crear el albarán.'));
        }
    }

    private function resetQuickModal(): void
    {
        $this->quickClientId = '';
        $this->quickClientAddressId = '';
        $this->quickLotId = '';
        $this->quickConceptName = '';
        $this->quickQty = '';
        $this->quickPrice = '';
        $this->quickTaxId = '';
        $this->quickPaymentType = '';
        $this->quickAvailableAddresses = [];
        $this->quickAvailableQty = 0;
    }
}
