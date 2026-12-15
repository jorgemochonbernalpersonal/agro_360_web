<?php

namespace App\Services\InventoryAudit;

final class AuditReport
{
    public const LIMITATIONS = [
        'La auditoría lee con un snapshot consistente solo cuando no hay una transacción previa; sobre datos activos puede reflejar un instante distinto al de otras auditorías.',
        'Las ventas con facturas borradas definitivamente, cosechas borradas o líneas sin harvest_id no son alcanzables desde la factura.',
        'Los movimientos de ledger de la pantalla antigua solo se atribuyen a una factura por su firma (reference_number y nota); si esos campos se editaron, el caso queda como probable.',
        'La corroboración física usa container_histories (tipo sale): si la cosecha no tenía contenedor o el historial se purgó, la duplicidad no pasa de probable.',
        'El historial físico no enlaza con facturas: la corroboración empareja salidas físicas y ventas del ledger por cantidad; una coincidencia accidental de cantidades no es detectable.',
        'Solo se ha probado con volumen sintético reducido: no hay análisis de planes de consulta ni de rendimiento sobre datos reales.',
        'Ninguna cantidad de este informe es una instrucción de reparación: los movimientos posteriores pueden hacer que no se pueda sumar o restar sin más.',
    ];

    /** @var array<string, Finding> */
    private array $findings = [];

    private int $harvests = 0;

    /** @var array<int, true> */
    private array $invoices = [];

    private int $movements = 0;

    /** @param  list<int>  $invoiceIds */
    public function recordHarvest(int $movements, array $invoiceIds): void
    {
        $this->harvests++;
        $this->movements += $movements;
        foreach ($invoiceIds as $id) {
            $this->invoices[$id] = true;
        }
    }

    public function add(Finding $finding): void
    {
        $this->findings[$finding->key()] = $finding;
    }

    /** @param  array<string, mixed>  $meta
     * @return array<string, mixed> */
    public function toArray(array $meta, AuditScope $scope): array
    {
        $findings = array_values($this->findings);
        usort($findings, fn (Finding $a, Finding $b) => [$a->harvestId, $a->invoiceId, $a->category->value, $a->code]
            <=> [$b->harvestId, $b->invoiceId, $b->category->value, $b->code]);

        return [
            'meta' => $meta + ['scope' => $scope->describe()],
            'summary' => $this->summary($findings),
            'findings' => array_map(fn (Finding $f) => $f->toArray(), $findings),
        ];
    }

    /** @param  list<Finding>  $findings
     * @return array<string, mixed> */
    private function summary(array $findings): array
    {
        $byCategory = array_fill_keys(array_map(fn (FindingCategory $c) => $c->value, FindingCategory::cases()), 0);
        $harvestsByCategory = array_map(fn () => [], $byCategory);
        $confirmed = ['ledger' => 0, 'physical' => 0];
        $estimated = ['ledger' => 0, 'physical' => 0];
        $flagged = [];
        $flaggedInvoices = [];
        $deficit = [];

        foreach ($findings as $f) {
            $byCategory[$f->category->value]++;
            $f->harvestId === null || $harvestsByCategory[$f->category->value][$f->harvestId] = true;
            if ($f->category !== FindingCategory::LegitimateOperation) {
                $f->harvestId === null || $flagged[$f->harvestId] = true;
                $f->invoiceId === null || $flaggedInvoices[$f->invoiceId] = true;
            }
            if ($f->reservationDeficitMilli !== null) {
                $deficit[$f->harvestId] = $f->reservationDeficitMilli;
            }
            if ($f->category === FindingCategory::DuplicateConfirmed) {
                $confirmed['ledger'] += $f->ledgerDifferenceMilli ?? 0;
                $confirmed['physical'] += $f->physicalDifferenceMilli ?? 0;
            } elseif ($f->category === FindingCategory::DuplicateProbable) {
                $estimated['ledger'] += $f->ledgerDifferenceMilli ?? 0;
                $estimated['physical'] += $f->physicalDifferenceMilli ?? 0;
            }
        }

        return [
            'harvests_analyzed' => $this->harvests,
            'invoices_analyzed' => count($this->invoices),
            'movements_analyzed' => $this->movements,
            'findings_by_category' => $byCategory,
            'harvests_by_category' => array_map('count', $harvestsByCategory),
            'harvests_with_findings' => count($flagged),
            'invoices_with_findings' => count($flaggedInvoices),
            'reservation_deficit_kg' => StockQuantity::kg(array_sum($deficit)),
            'physical_quantity_meaning' => 'physical = uvas que siguen en el contenedor pese a figurar vendidas (exceso físico registrado); no es una pérdida y no se debe sumar a las existencias.',
            'non_additive_quantities' => 'Las cantidades de ledger, físicas, estimadas, de déficit de reservas, de STOCK_INCONSISTENCY y de CONTAINER_OCCUPANCY_MISMATCH pueden describir los mismos kilos; no se suman entre sí. Los totales confirmado y estimado solo suman filas de duplicidad por factura.',
            'confirmed_quantities_kg' => ['ledger' => StockQuantity::kg($confirmed['ledger']), 'physical' => StockQuantity::kg($confirmed['physical'])],
            'estimated_quantities_kg' => ['ledger' => StockQuantity::kg($estimated['ledger']), 'physical' => StockQuantity::kg($estimated['physical'])],
            'limitations' => self::LIMITATIONS,
        ];
    }
}
