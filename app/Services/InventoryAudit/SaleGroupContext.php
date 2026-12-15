<?php

namespace App\Services\InventoryAudit;

use stdClass;

/** The rows and quantities one (invoice, harvest) classification works with. */
final readonly class SaleGroupContext
{
    /**
     * @param list<int>      $itemIds
     * @param list<stdClass> $linked
     * @param list<stdClass> $screen
     * @param list<stdClass> $confirmed
     * @param list<stdClass> $reversals
     */
    public function __construct(
        public HarvestAuditData $data,
        public HarvestEvidence $evidence,
        public stdClass $invoice,
        public array $itemIds,
        public int $lines,
        public array $linked,
        public array $screen,
        public array $confirmed,
        public array $reversals,
    ) {}

    /** @param  list<stdClass>  $rows */
    public function total(array $rows): int
    {
        return array_sum(array_map(fn (stdClass $r) => $r->sold_delta, $rows));
    }

    public function cancelled(): bool
    {
        return $this->invoice->status === 'cancelled' || $this->invoice->delivery_status === 'cancelled';
    }

    /** @return array<string, int> */
    public function laterActivity(): array
    {
        $own = array_merge($this->screen, $this->confirmed);
        $lastId = max(array_map(fn (stdClass $r) => (int) $r->id, $own));
        $firstAt = min(array_map(fn (stdClass $r) => (string) $r->created_at, $own));
        $later = array_filter($this->data->ledger, fn (stdClass $r) => (int) $r->id > $lastId);

        return [
            'later_sales' => count(array_filter($later, fn ($r) => LedgerSignature::isSale($r))),
            'adjustments_or_reversals' => count(array_filter($later, fn ($r) => in_array($r->movement_type, ['adjustment', 'unreserve', 'return', 'gift', 'loss'], true)
                || LedgerSignature::isReversal($r))),
            'container_moves' => count(array_filter($this->data->histories, fn ($h) => ! in_array($h->operation_type, ['fill', 'sale'], true)
                && (string) $h->created_at >= $firstAt)),
        ];
    }

    /** @param  array<string, int>  $later */
    public function finding(
        FindingCategory $category,
        string $code,
        Certainty $certainty,
        string $reason,
        string $recommendation,
        ?int $ledger = null,
        ?int $physical = null,
        array $later = [],
        ?string $meaning = null,
    ): Finding {
        $movementIds = array_map(fn (stdClass $r) => (int) $r->id, array_merge($this->screen, $this->linked));
        sort($movementIds);

        return new Finding(
            category: $category,
            code: $code,
            certainty: $certainty,
            reason: $reason,
            recommendation: $recommendation,
            sellerId: (int) $this->invoice->user_id,
            harvestId: (int) $this->data->harvest->id,
            invoiceId: (int) $this->invoice->invoice_id,
            containerId: $this->data->harvest->container_id === null ? null : (int) $this->data->harvest->container_id,
            itemIds: $this->itemIds,
            movementIds: array_values(array_unique($movementIds)),
            ledgerDifferenceMilli: $ledger,
            physicalDifferenceMilli: $physical,
            evidence: $this->evidenceLines(),
            limitations: $this->limitations(),
            reconstructionUnambiguous: $later === [] || array_sum($later) === 0,
            laterActivity: $later,
            physicalMeaning: $meaning,
        );
    }

    /** @return list<string> */
    private function evidenceLines(): array
    {
        $e = $this->evidence;

        return [
            'Líneas de la factura en esta cosecha: '.count($this->itemIds).' ('.StockQuantity::kg($this->lines).' kg).',
            'Filas de la pantalla antigua: '.count($this->screen).' ('.StockQuantity::kg($this->total($this->screen)).' kg).',
            'Ventas del observer vinculadas a las líneas: '.count($this->confirmed).' ('.StockQuantity::kg($this->total($this->confirmed)).' kg).',
            sprintf('Identidad de la cosecha: vendido en ledger %s = ventas físicas %s + pantalla %s (sin explicar %s).',
                StockQuantity::kg($e->ledgerSold), StockQuantity::kg($e->historySold), StockQuantity::kg($e->screenSold), StockQuantity::kg($e->unexplained())),
        ];
    }

    /** @return list<string> */
    private function limitations(): array
    {
        $limits = [];
        if (! $this->evidence->hasPhysicalRecord) {
            $limits[] = 'La cosecha no tiene contenedor: no hay corroboración física.';
        }
        $limits[] = 'El historial físico no enlaza con facturas: la corroboración se hace por cantidades emparejadas, no por factura.';
        if (! $this->evidence->exitsPairUp) {
            $limits[] = 'Las salidas físicas de la cosecha no emparejan una a una con las ventas del ledger: una coincidencia de totales no confirma una factura concreta.';
        }
        if ($this->evidence->hasReversals) {
            $limits[] = 'La cosecha tiene devoluciones o reversiones: la identidad de ventas no es concluyente.';
        }

        return $limits;
    }
}
