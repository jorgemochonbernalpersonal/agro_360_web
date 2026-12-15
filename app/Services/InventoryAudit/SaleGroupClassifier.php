<?php

namespace App\Services\InventoryAudit;

use stdClass;

/** Classifies what one harvest-sale invoice left in the stock ledger of one harvest. */
final class SaleGroupClassifier
{
    public function classify(HarvestAuditData $data, HarvestEvidence $evidence, stdClass $invoice): Finding
    {
        $items = $data->itemsByInvoice[(int) $invoice->invoice_id];
        $itemIds = array_map(fn (stdClass $i) => (int) $i->item_id, $items);
        $lines = array_sum(array_map(fn (stdClass $i) => StockQuantity::milli($i->quantity), $items));
        $id = (int) $invoice->invoice_id;

        $linked = array_values(array_filter($data->ledger, fn ($r) => in_array($r->invoice_item_id, $itemIds, true)));
        $screen = array_values(array_filter($data->ledger, fn ($r) => LedgerSignature::isScreenSaleOf($r, $id)));
        $confirmed = array_values(array_filter($linked, fn ($r) => LedgerSignature::isSale($r)));
        $reversals = array_values(array_filter($linked, fn ($r) => LedgerSignature::isReversal($r)
            || in_array($r->movement_type, ['unreserve', 'return'], true)));

        $ctx = new SaleGroupContext($data, $evidence, $invoice, $itemIds, $lines, $linked, $screen, $confirmed, $reversals);

        return $screen === [] ? $this->withoutScreenRow($ctx) : $this->withScreenRow($ctx);
    }

    private function withoutScreenRow(SaleGroupContext $c): Finding
    {
        $confirmedTotal = $c->total($c->confirmed);
        $delivered = $c->invoice->delivery_status === 'delivered';
        $cancelled = $c->cancelled();
        $netSold = $c->total($c->linked);

        if ($cancelled) {
            return $netSold === 0
                ? $c->finding(FindingCategory::LegitimateOperation, 'CANCELLED_WITH_NET_ZERO_SOLD', Certainty::Confirmed, 'La factura está cancelada y su efecto neto sobre lo vendido es cero.', 'Sin acción.')
                : $c->finding(FindingCategory::ManualReview, 'CANCELLED_WITH_SOLD_RESIDUE', Certainty::Unverifiable, 'La factura está cancelada pero conserva '.StockQuantity::kg($netSold).' kg como vendidos.', 'Revisar manualmente los movimientos de la factura.', ledger: $netSold);
        }
        if (! $delivered) {
            return $c->linked === []
                ? $c->finding(FindingCategory::IncompleteHistory, 'NO_RESERVATION_RECORD', Certainty::Unverifiable, 'La factura no entregada no tiene ningún movimiento de reserva en el ledger.', 'Comprobar si la factura es anterior al ledger de existencias.')
                : $c->finding(FindingCategory::LegitimateOperation, 'RESERVATION_ONLY', Certainty::Confirmed, 'Solo hay reserva: una reserva no es una salida física.', 'Sin acción.');
        }
        if ($confirmedTotal === $c->lines) {
            return $c->finding(FindingCategory::LegitimateOperation, 'SALE_CONFIRMED_ONCE', Certainty::Confirmed, 'La entrega tiene una única venta confirmada por cada línea y la cantidad coincide.', 'Sin acción.');
        }
        if ($confirmedTotal === 0) {
            return $c->finding(FindingCategory::IncompleteHistory, 'DELIVERED_WITHOUT_LEDGER_SALE', Certainty::Unverifiable, 'La factura figura entregada pero el ledger no tiene ninguna venta vinculada a sus líneas.', 'No inventar movimientos: revisar si el stock se movió por otra vía.');
        }

        return $c->finding(FindingCategory::ManualReview, 'CONFIRMED_QUANTITY_MISMATCH', Certainty::Unverifiable, 'Lo confirmado ('.StockQuantity::kg($confirmedTotal).' kg) no coincide con las líneas ('.StockQuantity::kg($c->lines).' kg).', 'Revisar manualmente.', ledger: $confirmedTotal - $c->lines);
    }

    private function withScreenRow(SaleGroupContext $c): Finding
    {
        $screenTotal = $c->total($c->screen);
        $confirmedTotal = $c->total($c->confirmed);

        if ($c->cancelled() || $c->reversals !== []) {
            return $c->finding(FindingCategory::ManualReview, 'SCREEN_ROW_WITH_REVERSAL', Certainty::Unverifiable, 'Hay una fila de la pantalla antigua y la factura se canceló o se revirtió después: el efecto neto no es inequívoco.', 'Revisar manualmente toda la secuencia de movimientos de la factura.', ledger: $screenTotal);
        }
        if ($screenTotal !== $c->lines || ($c->confirmed !== [] && $confirmedTotal !== $c->lines)) {
            return $c->finding(FindingCategory::ManualReview, 'SCREEN_ROW_QUANTITY_MISMATCH', Certainty::Unverifiable, 'Las cantidades de la pantalla antigua ('.StockQuantity::kg($screenTotal).' kg) o de la venta confirmada ('.StockQuantity::kg($confirmedTotal).' kg) no coinciden con las líneas ('.StockQuantity::kg($c->lines).' kg).', 'Revisar manualmente.', ledger: $screenTotal);
        }

        $double = $c->confirmed !== [];
        $code = $double ? 'DOUBLE_LEDGER_SALE' : 'LEDGER_SALE_PHYSICAL_NOT_REMOVED';
        $reason = $double
            ? 'La misma entrega produjo dos ventas en el ledger: la fila de la pantalla (sin línea ni contenedor) y la del observer. El peso salió una sola vez del contenedor.'
            : 'La pantalla antigua registró la venta en el ledger pero no hubo venta del observer: las uvas siguen en el contenedor pese a figurar vendidas.';
        $physical = $double ? 0 : $screenTotal;
        $meaning = $double ? 'sin_diferencia_fisica' : 'exceso_fisico_en_contenedor';

        if (! $c->evidence->identityHolds()) {
            return $c->finding(FindingCategory::DuplicateProbable, $code, Certainty::Probable, 'Patrón compatible con el defecto de la entrega duplicada, pero sin demostrar. No se puede demostrar: el total vendido de la cosecha no se explica solo con ventas físicas y filas de pantalla (o hay devoluciones o falta contenedor).', 'Revisar manualmente con inventario físico.', ledger: $screenTotal, physical: $physical, meaning: $meaning);
        }

        $later = $c->laterActivity();
        $ambiguous = $later['adjustments_or_reversals'] > 0 || $later['container_moves'] > 0;
        $category = $ambiguous ? FindingCategory::ManualReview : FindingCategory::DuplicateConfirmed;

        return $c->finding($category, $code, $ambiguous ? Certainty::Unverifiable : Certainty::Confirmed, $reason.($ambiguous ? ' Movimientos posteriores (ajustes, devoluciones o traslados) impiden dar el efecto actual por inequívoco.' : ''), $ambiguous || $later['later_sales'] > 0 ? 'Revisar manualmente: hay movimientos posteriores sobre la cosecha; no sumar ni restar la diferencia sin reconstruir el historial.' : 'Candidato a regularización por una unidad de reparación independiente, con aprobación humana.', ledger: $screenTotal, physical: $physical, later: $later, meaning: $meaning);
    }
}
