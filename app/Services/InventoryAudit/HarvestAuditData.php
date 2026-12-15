<?php

namespace App\Services\InventoryAudit;

use stdClass;

/** Everything the rules need about one harvest, already loaded in bulk. */
final readonly class HarvestAuditData
{
    /**
     * @param list<stdClass>             $ledger           harvest_stocks rows by id, each with int sold_delta (thousandths)
     * @param list<stdClass>             $histories        container_histories rows of the harvest
     * @param list<stdClass>             $states           container_current_states rows of the harvest
     * @param array<int, stdClass>       $invoices         in-scope invoices touching the harvest, by id
     * @param array<int, list<stdClass>> $itemsByInvoice   invoice_items of the harvest per in-scope invoice
     * @param int                        $expectedReserved thousandths the pending invoices of the harvest should still hold reserved (all dates, all holders)
     * @param int                        $pendingInvoices  pending invoices behind that figure
     */
    public function __construct(
        public stdClass $harvest,
        public array $ledger,
        public array $histories,
        public array $states,
        public array $invoices,
        public array $itemsByInvoice,
        public int $expectedReserved = 0,
        public int $pendingInvoices = 0,
    ) {}
}
