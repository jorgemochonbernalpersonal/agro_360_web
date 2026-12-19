<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use RuntimeException;

class GeneralInvoiceContext
{
    private const TYPES_WITH_OWN_LINES = ['producer_sale', 'harvest_sale', 'grape_purchase'];

    private const TYPES_THAT_KEEP_PAID_DOCUMENTS = ['wine_sale', 'grape_purchase'];

    public function assertCanEditLines(Invoice $invoice): void
    {
        if (in_array($invoice->invoice_type, self::TYPES_WITH_OWN_LINES, true)) {
            throw $this->belongsElsewhere();
        }
    }

    public function assertCanChangeDelivery(Invoice $invoice): void
    {
        if (! $this->canChangeDelivery($invoice)) {
            throw $this->belongsElsewhere();
        }
    }

    public function assertCanWithdraw(Invoice $invoice): void
    {
        if (! $this->canWithdraw($invoice)) {
            throw $this->belongsElsewhere();
        }

        if ($invoice->payment_status === 'paid'
            && in_array($invoice->invoice_type, self::TYPES_THAT_KEEP_PAID_DOCUMENTS, true)) {
            throw new RuntimeException(__('No se puede cancelar una factura ya cobrada.'));
        }
    }

    public function canChangeDelivery(Invoice $invoice): bool
    {
        return $invoice->invoice_type !== 'harvest_sale';
    }

    public function canWithdraw(Invoice $invoice): bool
    {
        return $invoice->invoice_type !== 'harvest_sale';
    }

    public function canIssue(Invoice $invoice): bool
    {
        return $invoice->invoice_type !== 'grape_purchase';
    }

    private function belongsElsewhere(): RuntimeException
    {
        return new RuntimeException(__('Gestiona este documento desde su pantalla específica.'));
    }
}
