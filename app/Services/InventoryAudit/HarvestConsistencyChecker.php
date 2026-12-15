<?php

namespace App\Services\InventoryAudit;

/** Harvest-level checks that do not depend on a particular invoice. */
final class HarvestConsistencyChecker
{
    private const TOLERANCE = 10; // thousandths: container_current_states keeps two decimals

    /** @return list<Finding> */
    public function check(HarvestAuditData $data, HarvestEvidence $evidence): array
    {
        $harvestId = (int) $data->harvest->id;
        $containerId = $data->harvest->container_id === null ? null : (int) $data->harvest->container_id;

        if ($data->ledger === []) {
            return [new Finding(FindingCategory::IncompleteHistory, 'NO_LEDGER', Certainty::Unverifiable,
                'La cosecha tiene facturas pero ningún movimiento de ledger.', 'No inventar existencias: revisar el origen de la cosecha.',
                sellerId: $this->seller($data), harvestId: $harvestId, containerId: $containerId)];
        }

        $last = $data->ledger[array_key_last($data->ledger)];
        $findings = [];
        $arithmetic = StockQuantity::milli($last->available_qty) + StockQuantity::milli($last->reserved_qty) + StockQuantity::milli($last->sold_qty)
            + StockQuantity::milli($last->gifted_qty) + StockQuantity::milli($last->lost_qty) - StockQuantity::milli($last->quantity_after);
        if (abs($arithmetic) > self::TOLERANCE) {
            $findings[] = new Finding(FindingCategory::StockInconsistency, 'LEDGER_ARITHMETIC', Certainty::Confirmed,
                'En el último movimiento, disponible + reservado + vendido + regalado + perdido no suma la cantidad total.',
                'Revisar el último movimiento del ledger; no se atribuye al doble descuento.',
                sellerId: $this->seller($data), harvestId: $harvestId, containerId: $containerId, movementIds: [(int) $last->id], ledgerDifferenceMilli: $arithmetic);
        }

        $findings = array_merge($findings, $this->reservations($data, $last, $harvestId, $containerId));

        return array_merge($findings, $this->physical($data, $evidence, $last, $harvestId, $containerId));
    }

    /** @return list<Finding> */
    private function physical(HarvestAuditData $data, HarvestEvidence $evidence, \stdClass $last, int $harvestId, ?int $containerId): array
    {
        if ($data->states === []) {
            return $containerId === null ? [] : [new Finding(FindingCategory::IncompleteHistory, 'MISSING_CONTAINER_STATE', Certainty::Unverifiable,
                'La cosecha tiene contenedor pero ningún estado de contenedor: no se puede comprobar el stock físico.', 'No inventar existencias.',
                sellerId: $this->seller($data), harvestId: $harvestId, containerId: $containerId)];
        }

        $state = array_sum(array_map(fn ($s) => StockQuantity::milli($s->current_quantity), $data->states));
        $ledgerPhysical = StockQuantity::milli($last->quantity_after) - StockQuantity::milli($last->sold_qty)
            - StockQuantity::milli($last->gifted_qty) - StockQuantity::milli($last->lost_qty);
        $residual = ($state - $ledgerPhysical) - $evidence->screenSold;

        if (abs($residual) <= self::TOLERANCE) {
            return [];
        }

        return [new Finding(FindingCategory::StockInconsistency, 'PHYSICAL_STATE_MISMATCH', Certainty::Confirmed,
            'El stock físico de los estados ('.StockQuantity::kg($state).' kg) no coincide con el del ledger ('.StockQuantity::kg($ledgerPhysical).' kg) '
            .'ni siquiera descontando las filas de la pantalla antigua. No se atribuye al doble descuento.',
            'Comparar con un inventario físico antes de cualquier ajuste.',
            sellerId: $this->seller($data), harvestId: $harvestId, containerId: $containerId, movementIds: [(int) $last->id], physicalDifferenceMilli: $residual,
            evidence: ['Filas de la pantalla antigua descontadas: '.StockQuantity::kg($evidence->screenSold).' kg.'])];
    }

    /**
     * Aggregate only: the ledger cannot say which pending invoice lost its reservation, so no invoice is named
     * as harmed. A surplus of reservations is not reported (other flows also reserve).
     *
     * @return list<Finding>
     */
    private function reservations(HarvestAuditData $data, \stdClass $last, int $harvestId, ?int $containerId): array
    {
        $deficit = $data->expectedReserved - StockQuantity::milli($last->reserved_qty);
        if ($deficit <= self::TOLERANCE) {
            return [];
        }
        $oldDefect = array_filter($data->ledger, fn ($r) => LedgerSignature::isAnyScreenSale($r)) !== [];

        return [new Finding(FindingCategory::StockInconsistency, 'RESERVATION_DEFICIT', $oldDefect ? Certainty::Probable : Certainty::Unverifiable,
            'Las facturas pendientes de la cosecha ('.$data->pendingInvoices.') deberían tener '.StockQuantity::kg($data->expectedReserved).' kg reservados y el ledger solo registra '
            .StockQuantity::kg(StockQuantity::milli($last->reserved_qty)).' kg: faltan '.StockQuantity::kg($deficit).' kg de reserva. '
            .($oldDefect ? 'Es compatible con una entrega antigua que consumió reservas de otras facturas, pero el ledger no permite saber cuáles. ' : '')
            .'Sus entregas posteriores podrían no descontar el contenedor.',
            'No atribuir el déficit a una factura concreta ni recrear reservas sin revisar el historial; esta cantidad no se suma a las de otros hallazgos.',
            sellerId: $this->seller($data), harvestId: $harvestId, containerId: $containerId, movementIds: [(int) $last->id], reservationDeficitMilli: $deficit,
            limitations: ['Agregado por cosecha: el esquema histórico no enlaza una reserva consumida con la operación que la consumió.'])];
    }

    private function seller(HarvestAuditData $data): ?int
    {
        $invoice = $data->invoices === [] ? null : $data->invoices[array_key_first($data->invoices)];

        return $invoice === null ? null : (int) $invoice->user_id;
    }
}
