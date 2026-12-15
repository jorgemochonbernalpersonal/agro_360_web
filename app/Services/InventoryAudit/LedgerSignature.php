<?php

namespace App\Services\InventoryAudit;

use stdClass;

/**
 * Footprints of the movements written before the integrity fix (commit 909952c0).
 *
 * The old sale screen wrote a ledger-only `sale` row: no invoice_item_id, no
 * container_id, reference_number = invoice id and the note "Entregado en
 * factura #<id>". The invoice observer wrote its own `sale` row linked to the
 * invoice item with the note "Venta confirmada - Factura #<number> aprobada".
 */
final class LedgerSignature
{
    private const SCREEN_NOTE = '/^Entregado en factura #(\d+)$/';

    private const OBSERVER_NOTE = 'Venta confirmada - Factura #';

    public static function isSale(stdClass $row): bool
    {
        return $row->movement_type === 'sale';
    }

    /** Exact old-screen footprint for this invoice: reference and note both name it. */
    public static function isScreenSaleOf(stdClass $row, int $invoiceId): bool
    {
        return self::isUnlinkedLedgerOnlySale($row)
            && (string) $row->reference_number === (string) $invoiceId
            && (string) $row->notes === "Entregado en factura #{$invoiceId}";
    }

    /** Exact screen footprint, whichever invoice it names. */
    public static function isAnyScreenSale(stdClass $row): bool
    {
        return self::isUnlinkedLedgerOnlySale($row)
            && preg_match(self::SCREEN_NOTE, (string) $row->notes, $m) === 1
            && (string) $row->reference_number === $m[1];
    }

    /** Looks like the screen row but its references are missing or contradictory. */
    public static function isPartialScreenSale(stdClass $row): bool
    {
        return self::isUnlinkedLedgerOnlySale($row)
            && str_starts_with((string) $row->notes, 'Entregado en factura')
            && ! self::isAnyScreenSale($row);
    }

    /** Observer row whose invoice item no longer exists (the FK was set to null). */
    public static function isOrphanObserverSale(stdClass $row): bool
    {
        return self::isSale($row)
            && $row->invoice_item_id === null
            && str_starts_with((string) $row->notes, self::OBSERVER_NOTE);
    }

    public static function isReversal(stdClass $row): bool
    {
        return $row->sold_delta < 0;
    }

    private static function isUnlinkedLedgerOnlySale(stdClass $row): bool
    {
        return self::isSale($row) && $row->invoice_item_id === null && $row->container_id === null;
    }
}
