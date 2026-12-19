<?php

namespace App\Services;

use App\Models\Invoice;
use RuntimeException;

class InvoiceEmissionGuard
{
    public function lockDraftForEmission(int $invoiceId, int $userId, ?string $invoiceType = null): Invoice
    {
        $invoice = Invoice::where('id', $invoiceId)
            ->where('user_id', $userId)
            ->when($invoiceType, fn ($query) => $query->where('invoice_type', $invoiceType))
            ->lockForUpdate()
            ->first();

        if (! $invoice || $invoice->status !== 'draft') {
            throw new RuntimeException(__('La factura ya no está en borrador.'));
        }

        return $invoice;
    }

    public function lockForRectification(int $invoiceId, int $userId): Invoice
    {
        $invoice = Invoice::where('id', $invoiceId)
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->first();

        if (! $invoice) {
            throw new RuntimeException(__('La factura original ya no es válida para rectificar.'));
        }

        $this->assertRectifiable($invoice);

        return $invoice;
    }

    public function assertRectifiable(Invoice $invoice): void
    {
        if ($invoice->status !== 'sent') {
            throw new RuntimeException(__('La factura original ya no es válida para rectificar.'));
        }

        if ($invoice->corrective) {
            throw new RuntimeException(__('Una rectificativa no puede rectificarse a sí misma.'));
        }

        if (Invoice::where('corrected_invoice_id', $invoice->id)->exists()) {
            throw new RuntimeException(__('Esta factura ya tiene una rectificativa asociada.'));
        }
    }
}
