<?php

namespace App\Livewire\Concerns;

use App\Services\ContainerStockService;
use App\Services\InvoiceDeliveryGuard;

trait PersistsInvoiceStatuses
{
    private function persistStatuses(): void
    {
        try {
            app(ContainerStockService::class)->withInvoiceLocked($this->invoice, function () {
                app(InvoiceDeliveryGuard::class)->assertCanSave($this->invoice, (string) $this->delivery_status);

                $this->invoice->update([
                    'delivery_status' => $this->delivery_status,
                    'payment_status' => $this->payment_status,
                    'payment_type' => $this->payment_type ?: null,
                    'payment_date' => $this->payment_status === 'paid' ? ($this->payment_date ?: null) : null,
                ]);
            });
        } catch (\RuntimeException $e) {
            if ($e instanceof \PDOException) {
                throw $e;
            }

            $this->invoice->refresh();
            $this->delivery_status = $this->invoice->delivery_status;
            $this->toastError($e->getMessage());

            return;
        }

        $this->invoice->refresh();
        $this->toastSuccess(__('Estados actualizados correctamente.'));
    }

    private function persistPaymentStatus(): void
    {
        app(ContainerStockService::class)->withInvoiceLocked($this->invoice, fn () => $this->invoice->update([
            'payment_status' => $this->payment_status,
            'payment_type' => $this->payment_type ?: null,
            'payment_date' => $this->payment_status === 'paid' ? ($this->payment_date ?: null) : null,
        ]));
        $this->invoice->refresh();
    }
}
