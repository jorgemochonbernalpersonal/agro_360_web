<?php

namespace App\Services\InventoryAudit;

/** Harvest-level quantities every sale rule is checked against (thousandths of a kilogram). */
final readonly class HarvestEvidence
{
    public function __construct(
        public int $ledgerSold,
        public int $historySold,
        public int $screenSold,
        public bool $hasReversals,
        public bool $hasPhysicalRecord,
        public bool $exitsPairUp = true,
    ) {}

    public static function from(HarvestAuditData $data): self
    {
        $last = $data->ledger === [] ? null : $data->ledger[array_key_last($data->ledger)];
        $screen = 0;
        $reversals = false;
        foreach ($data->ledger as $row) {
            $screen += LedgerSignature::isAnyScreenSale($row) ? $row->sold_delta : 0;
            $reversals = $reversals || LedgerSignature::isReversal($row);
        }
        $historySold = 0;
        $exits = [];
        foreach ($data->histories as $history) {
            if ($history->operation_type === 'sale') {
                $exits[] = -StockQuantity::milli($history->quantity);
                $historySold += end($exits);
            }
        }
        $ledgerSales = [];
        foreach ($data->ledger as $row) {
            if (LedgerSignature::isSale($row) && ! LedgerSignature::isAnyScreenSale($row)) {
                $ledgerSales[] = $row->sold_delta;
            }
        }
        sort($exits);
        sort($ledgerSales);

        return new self(
            $last === null ? 0 : StockQuantity::milli($last->sold_qty),
            $historySold,
            $screen,
            $reversals,
            $data->harvest->container_id !== null,
            $exits === $ledgerSales,
        );
    }

    /** What the ledger sold without leaving a physical trace and without a screen footprint. */
    public function unexplained(): int
    {
        return $this->ledgerSold - $this->historySold - $this->screenSold;
    }

    /**
     * True when sold_qty = physical sale histories + screen rows with nothing left over, and every
     * physical exit has a ledger sale of the same quantity (and the other way round). Equal totals
     * alone can be a coincidence of unrelated quantities; the history table has no invoice link,
     * so quantities are the only pairing available.
     */
    public function identityHolds(): bool
    {
        return $this->hasPhysicalRecord && ! $this->hasReversals && $this->unexplained() === 0 && $this->exitsPairUp;
    }
}
