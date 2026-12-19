<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Services\ContainerStockService;
use App\Services\InvoiceDeliveryGuard;
use App\Services\ProductStockService;

class InvoiceDeliveryService
{
    public function __construct(
        private InvoiceDeliveryGuard $guard,
        private ContainerStockService $inventory,
    ) {}

    public function complete(Invoice $invoice, string $target): void
    {
        $this->inventory->withInvoiceLocked($invoice, function () use ($invoice, $target) {
            $this->guard->assertCanMove($invoice, $target);

            if ($target === 'delivered') {
                $this->moveProductStock($invoice, 'deliver');
            } else {
                $this->releaseProductStock($invoice);
            }

            $invoice->update(['delivery_status' => $target]);
        });
    }

    public function releaseProductStock(Invoice $invoice): void
    {
        if ($invoice->delivery_status !== 'cancelled') {
            $this->moveProductStock($invoice, 'cancel');
        }
    }

    private function moveProductStock(Invoice $invoice, string $action): void
    {
        if ($invoice->corrective) {
            return;
        }

        $invoice->load('items.wineLot');
        ProductStockService::moveForInvoice($invoice, $action);
    }
}
