<?php

namespace App\Observers;

use App\Models\Harvest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Services\ContainerStockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InvoiceObserver
{
    public function __construct(
        private ContainerStockService $stockService
    ) {}

    /**
     * Al crear una factura draft: reserva stock para todos sus items de cosecha.
     * (Los items creados después disparan InvoiceItemObserver::created, no este método.)
     * También captura el snapshot de facturación del cliente.
     */
    public function created(Invoice $invoice): void
    {
        try {
            $invoice->load('items.harvest');

            if ($invoice->status === 'draft') {
                DB::transaction(function () use ($invoice) {
                    foreach ($invoice->items as $item) {
                        if (! $item->harvest_id) {
                            continue;
                        }
                        $this->stockService->reserveStock($item->harvest, $item);
                    }
                });
            }

            $invoice->updateQuietly(['order_date' => now()]);

            $this->populateBillingSnapshot($invoice);
        } catch (\Exception $e) {
            Log::error('[InvoiceObserver] Error al crear factura', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Antes de guardar: valida transiciones de estado prohibidas.
     * Lanza excepción para impedir el guardado.
     */
    public function updating(Invoice $invoice): void
    {
        $oldStatus = $invoice->getOriginal('status');
        $newStatus = $invoice->status;
        $oldDeliveryStatus = $invoice->getOriginal('delivery_status');
        $newDeliveryStatus = $invoice->delivery_status;

        if ($oldStatus !== 'draft'
            && $invoice->isDirty('invoice_number')
            && $invoice->getOriginal('invoice_number') !== null
            && $invoice->getOriginal('invoice_number') !== '') {
            throw new \RuntimeException(__('El número de una factura emitida no se puede modificar.'));
        }

        // Prohibir cancelar una factura ya enviada/emitida formalmente
        // Los borradores (draft) sí se pueden cancelar aunque tengan número asignado
        if ($newStatus === 'cancelled' && $oldStatus === 'sent') {
            throw new \Exception(
                'No se puede cancelar la factura '.$invoice->invoice_number.'. Debe crear una factura rectificativa.'
            );
        }

        // Prohibir cancelar una entrega ya marcada como entregada
        if ($oldDeliveryStatus === 'delivered' && $newDeliveryStatus === 'cancelled') {
            throw new \Exception(
                'No se puede cancelar una entrega ya marcada como entregada. Cancele la factura completa si corresponde.'
            );
        }
    }

    /**
     * Al actualizar una factura: gestiona transiciones de estado y stock.
     */
    public function updated(Invoice $invoice): void
    {
        $oldStatus = $invoice->getOriginal('status');
        $newStatus = $invoice->status;
        // Fallback al default de BD ('pending'): un modelo creado en memoria sin
        // recargar desde BD no tiene hidratado el default de columna, y dejaría
        // null aquí en vez del string que exige handleDeliveryStatusChange().
        $oldDeliveryStatus = $invoice->getOriginal('delivery_status') ?? 'pending';
        $newDeliveryStatus = $invoice->delivery_status ?? 'pending';
        $oldPaymentStatus = $invoice->getOriginal('payment_status');
        $newPaymentStatus = $invoice->payment_status;

        try {
            // delivery_status tiene prioridad sobre status para el stock
            if ($oldDeliveryStatus !== $newDeliveryStatus) {
                $this->handleDeliveryStatusChange($invoice, $oldDeliveryStatus, $newDeliveryStatus);
            } elseif ($oldStatus !== $newStatus) {
                $this->handleStatusChange($invoice, $oldStatus, $newStatus);
            }

            if ($oldPaymentStatus !== $newPaymentStatus) {
                $this->handlePaymentStatusChange($invoice, $oldPaymentStatus, $newPaymentStatus);
            }
        } catch (\Exception $e) {
            Log::error('[InvoiceObserver] Error al actualizar factura', [
                'invoice_id' => $invoice->id,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'old_delivery_status' => $oldDeliveryStatus,
                'new_delivery_status' => $newDeliveryStatus,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Al eliminar una factura: libera todo el stock.
     *
     * El flujo habitual es update(['status' => 'cancelled']) (que ya libera el
     * stock vía updating()/updated()) seguido de delete(). Si aquí volviéramos a
     * liberar porque $invoice->status ya es 'cancelled', duplicaríamos el abono
     * a available_qty (y el incrementUsedCapacity si venía de una venta). Por
     * eso solo liberamos cuando la factura se elimina directamente desde un
     * estado donde el stock nunca se liberó (p. ej. sigue en draft con reserva
     * activa).
     */
    public function deleting(Invoice $invoice): void
    {
        if ($invoice->status === 'cancelled') {
            return;
        }

        try {
            $this->releaseAllStock($invoice);
        } catch (\Exception $e) {
            Log::error('[InvoiceObserver] Error al eliminar factura', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Transiciones de estado
    // -------------------------------------------------------------------------

    /**
     * Cambio de delivery_status: trigger principal de movimientos de stock.
     *
     * Modelo Vinai2: delivery_status controla stock FÍSICO.
     *   - pending → delivered: reserved → sold (las mercancías salen)
     *   - * → cancelled: restore a available (las mercancías vuelven)
     */
    protected function handleDeliveryStatusChange(Invoice $invoice, string $oldStatus, string $newStatus): void
    {
        // Registrar fecha de albarán al entregar
        if ($newStatus === 'delivered' && ! $invoice->delivery_note_date) {
            $invoice->updateQuietly(['delivery_note_date' => now()]);
        }

        $invoice->unsetRelation('items');

        if ($newStatus === 'delivered' && $oldStatus !== 'delivered') {
            $this->confirmDeliveryStock($invoice);
        } elseif ($newStatus === 'cancelled' && $oldStatus !== 'cancelled') {
            $this->restoreDeliveryStock($invoice, $oldStatus);
        }
    }

    /**
     * Cambio de status: controla el DOCUMENTO y convierte stock según la transición.
     *
     * draft → sent: asignar número + snapshot + convertir reservas en ventas.
     * sent → draft: revertir ventas a reservas.
     * → cancelled: liberar stock como fallback de seguridad.
     */
    protected function handleStatusChange(Invoice $invoice, string $oldStatus, string $newStatus): void
    {
        if ($oldStatus === 'draft' && $newStatus === 'sent') {
            if (! $invoice->invoice_number) {
                $settings = \App\Models\InvoicingSetting::getOrCreateForUser($invoice->user_id);
                $invoiceNumber = $settings->generateAndIncrementInvoiceCode();
                $invoice->updateQuietly(['invoice_number' => $invoiceNumber]);
            }
            $this->populateBillingSnapshot($invoice);
            // Stock no se mueve aquí: reserved→sold ocurre al confirmar entrega (delivery_status→delivered).
        }

        // sent → draft: revertir ventas a reservas, solo si la entrega ya se había
        // confirmado (delivery_status='delivered'). Si no, el stock nunca dejó de
        // estar reservado (único disparador de venta: delivery_status→delivered) y
        // revertir aquí duplicaría la reserva.
        elseif ($oldStatus === 'sent' && $newStatus === 'draft' && $invoice->delivery_status === 'delivered') {
            $this->moveHarvestStock(
                $invoice,
                fn (Harvest $harvest, InvoiceItem $item) => $this->stockService->revertSaleToReservation($harvest, $item)
            );
        }

        // Cualquier estado → cancelled: liberar stock (safety net)
        // El guard que impide cancelar si oldStatus=sent está en updating().
        // Normalmente el stock se libera vía delivery_status → cancelled,
        // pero si alguien cancela un draft sin cambiar delivery_status, cubrimos aquí.
        elseif ($newStatus === 'cancelled') {
            $this->releaseAllStock($invoice);
        }
    }

    protected function handlePaymentStatusChange(Invoice $invoice, string $oldStatus, string $newStatus): void
    {
        if ($newStatus === 'paid' && ! $invoice->payment_date) {
            $invoice->updateQuietly(['payment_date' => now()]);
        } elseif ($oldStatus === 'paid' && $newStatus !== 'paid') {
            $invoice->updateQuietly(['payment_date' => null]);
        }
    }

    // -------------------------------------------------------------------------
    // Helpers de stock
    // -------------------------------------------------------------------------

    /**
     * Entrega confirmada: reserved → sold para items de cosecha.
     * (Los items de producto/wine_lot se gestionan por ProductStockService en los componentes.)
     */
    protected function confirmDeliveryStock(Invoice $invoice): void
    {
        $this->moveHarvestStock(
            $invoice,
            fn (Harvest $harvest, InvoiceItem $item) => $this->stockService->confirmSale($harvest, $item, $invoice->invoice_number ?? '')
        );

        Log::info('[InvoiceObserver] Stock de cosecha confirmado por entrega', [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
        ]);
    }

    /**
     * Entrega cancelada: restore stock de cosecha según delivery_status anterior.
     */
    protected function restoreDeliveryStock(Invoice $invoice, string $oldDeliveryStatus): void
    {
        // Si ya estaba entregado, el stock está en sold → volver a available
        // Si estaba pending, el stock está en reserved → volver a available
        $fromStatus = $oldDeliveryStatus === 'delivered' ? 'sent' : 'draft';

        $this->moveHarvestStock(
            $invoice,
            fn (Harvest $harvest, InvoiceItem $item) => $this->stockService->releaseFromInvoice($harvest, $item, $fromStatus)
        );

        Log::info('[InvoiceObserver] Stock de cosecha restaurado por cancelación de entrega', [
            'invoice_id' => $invoice->id,
            'old_delivery_status' => $oldDeliveryStatus,
        ]);
    }

    /**
     * El estado de entrega dice dónde está la uva; el del documento no.
     * Con la entrega cancelada el stock ya se devolvió.
     */
    protected function releaseAllStock(Invoice $invoice): void
    {
        if ($invoice->delivery_status === 'cancelled') {
            return;
        }

        $fromStatus = $invoice->delivery_status === 'delivered' ? 'sent' : 'draft';

        $this->moveHarvestStock(
            $invoice,
            fn (Harvest $harvest, InvoiceItem $item) => $this->stockService->releaseFromInvoice($harvest, $item, $fromStatus)
        );

        Log::info('[InvoiceObserver] Todo el stock liberado', [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'from_status' => $fromStatus,
        ]);
    }

    /**
     * Mueve las líneas de cosecha en una sola transacción, con todos sus bloqueos tomados antes.
     * Un conflicto de concurrencia sale como excepción de mensaje público, sin SQL.
     *
     * @param callable(Harvest, InvoiceItem): void $move
     */
    private function moveHarvestStock(Invoice $invoice, callable $move): void
    {
        $this->stockService->withInvoiceLocked($invoice, function () use ($invoice, $move) {
            $invoice->loadMissing('items.harvest');

            foreach ($invoice->items as $item) {
                if ($item->harvest_id) {
                    $move($item->harvest, $item);
                }
            }
        });
    }

    // -------------------------------------------------------------------------
    // Snapshot de facturación
    // -------------------------------------------------------------------------

    /**
     * Captura los datos del cliente en los campos billing_* de la factura.
     * Se llama en created() y en el momento de emitir (draft→sent) para
     * garantizar que la factura siempre refleja los datos vigentes del cliente
     * en el momento de su emisión formal.
     */
    private function populateBillingSnapshot(Invoice $invoice): void
    {
        // Forzar recarga para capturar cambios posteriores a la creación del borrador
        $invoice->load('client');

        $client = $invoice->client;

        if (! $client) {
            return;
        }

        // Determinar la dirección a usar: la de la factura, la por defecto, o ninguna
        $address = null;

        if ($invoice->client_address_id) {
            $address = $client->addresses()
                ->with(['municipality', 'province'])
                ->find($invoice->client_address_id);
        }

        if (! $address) {
            $address = $client->addresses()
                ->with(['municipality', 'province'])
                ->where('is_default', true)
                ->first();
        }

        $invoice->updateQuietly([
            'billing_company_name' => $client->company_name,
            'billing_company_document' => $client->company_document ?: $client->particular_document,
            'billing_first_name' => ($address?->first_name) ?: $client->first_name,
            'billing_last_name' => ($address?->last_name) ?: $client->last_name,
            'billing_email' => ($address?->email) ?: $client->email,
            'billing_phone' => ($address?->phone) ?: $client->phone,
            'billing_address' => $address?->address,
            'billing_postal_code' => $address?->postal_code,
            'billing_city' => $address?->municipality?->name,
            'billing_state' => $address?->province?->name,
            'billing_country' => __('España'),
        ]);
    }
}
