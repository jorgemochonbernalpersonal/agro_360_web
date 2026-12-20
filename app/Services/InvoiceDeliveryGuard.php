<?php

namespace App\Services;

use App\Models\Invoice;
use RuntimeException;

class InvoiceDeliveryGuard
{
    private const STATUSES = ['pending', 'in_transit', 'delivered', 'cancelled'];

    private const FINAL_STATUSES = ['delivered', 'cancelled'];

    public function assertCanMove(Invoice $locked, string $target): void
    {
        $this->assertCanSave($locked, $target);

        if (in_array($locked->delivery_status, self::FINAL_STATUSES, true)) {
            throw $this->outdated();
        }

        if (Invoice::where('corrected_invoice_id', $locked->id)->exists()) {
            throw new RuntimeException($target === 'delivered'
                ? __('Una factura rectificada no se puede entregar.')
                : __('El stock de una factura rectificada ya se devolvió.'));
        }
    }

    public function assertCanSave(Invoice $locked, string $target): void
    {
        if ($locked->status === 'cancelled') {
            throw new RuntimeException(__('No se puede modificar una factura cancelada.'));
        }

        if (! in_array($target, self::STATUSES, true)) {
            throw new RuntimeException(__('El estado de entrega no es válido.'));
        }

        if (in_array($locked->delivery_status, self::FINAL_STATUSES, true) && $locked->delivery_status !== $target) {
            throw $this->outdated();
        }
    }

    private function outdated(): RuntimeException
    {
        return new RuntimeException(__('La entrega ya se había actualizado. Revisa el estado actual.'));
    }
}
