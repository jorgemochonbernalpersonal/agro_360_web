<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\InvoicingSetting;
use App\Services\InvoiceEmissionGuard;
use Illuminate\Support\Facades\DB;

class InvoiceEmissionService
{
    public function __construct(private InvoiceEmissionGuard $guard) {}

    public function emit(int $invoiceId, int $userId, string $invoiceDate, ?string $invoiceType = null): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $userId, $invoiceDate, $invoiceType) {
            $invoice = $this->guard->lockDraftForEmission($invoiceId, $userId, $invoiceType);

            $invoice->update([
                'status' => 'sent',
                'invoice_date' => $invoiceDate,
                'invoice_number' => InvoicingSetting::getOrCreateForUser($userId)->generateAndIncrementInvoiceCode(),
            ]);

            return $invoice;
        });
    }
}
