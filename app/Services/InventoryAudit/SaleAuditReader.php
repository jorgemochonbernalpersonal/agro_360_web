<?php

namespace App\Services\InventoryAudit;

use Illuminate\Database\Query\Builder;
use stdClass;

/** Read-only access to the tables the audit needs. Only SELECT statements are issued. */
final class SaleAuditReader
{
    public function __construct(private readonly AuditConnection $connection) {}

    /** @return list<int> ids of the next harvests in scope, ascending, after $afterId */
    public function nextHarvestIds(AuditScope $scope, int $afterId, int $limit): array
    {
        return $this->harvestsInScope($scope, $afterId)->distinct()->orderBy('ii.harvest_id')->limit($limit)->pluck('ii.harvest_id')
            ->map(fn ($id) => (int) $id)->all();
    }

    /** Harvests still pending after $afterId; used to say how much a limited run left unprocessed. */
    public function remainingHarvests(AuditScope $scope, int $afterId): int
    {
        return (int) $this->harvestsInScope($scope, $afterId)->distinct()->count('ii.harvest_id');
    }

    /**
     * @param list<int> $harvestIds
     *
     * @return list<HarvestAuditData>
     */
    public function load(array $harvestIds, AuditScope $scope): array
    {
        $harvests = $this->connection->db()->table('harvests')->whereIn('id', $harvestIds)->get()->keyBy('id');
        $ledger = $this->groupBy($this->connection->db()->table('harvest_stocks')->whereIn('harvest_id', $harvestIds)->orderBy('id')->get(), 'harvest_id');
        $histories = $this->groupBy($this->connection->db()->table('container_histories')->whereIn('harvest_id', $harvestIds)->orderBy('id')->get(), 'harvest_id');
        $states = $this->groupBy($this->connection->db()->table('container_current_states')->whereIn('harvest_id', $harvestIds)->orderBy('id')->get(), 'harvest_id');
        [$invoices, $items] = $this->loadInvoices($harvestIds, $scope);
        $pending = $this->pendingItems($harvestIds);

        $result = [];
        foreach ($harvestIds as $id) {
            if (! isset($harvests[$id])) {
                continue;
            }
            [$expected, $count] = $this->expectedReservation($pending[$id] ?? [], $ledger[$id] ?? []);
            $result[] = new HarvestAuditData(
                $harvests[$id],
                $this->withSoldDeltas($ledger[$id] ?? []),
                $histories[$id] ?? [],
                $states[$id] ?? [],
                $invoices[$id] ?? [],
                $items[$id] ?? [],
                $expected,
                $count,
            );
        }

        return $result;
    }

    /** @param  list<int>  $containerIds
     * @return array<int, array{used: int, states: int, foreign: bool}> */
    public function containerOccupancy(array $containerIds): array
    {
        if ($containerIds === []) {
            return [];
        }
        $containers = $this->connection->db()->table('containers')->whereIn('id', $containerIds)->get(['id', 'used_capacity'])->keyBy('id');
        $states = $this->connection->db()->table('container_current_states')->whereIn('container_id', $containerIds)->get()->groupBy('container_id');

        $result = [];
        foreach ($containers as $id => $container) {
            $rows = $states[$id] ?? collect();
            $result[(int) $id] = [
                'used' => StockQuantity::milli($container->used_capacity),
                'states' => $rows->sum(fn (stdClass $s) => StockQuantity::milli($s->current_quantity)),
                'foreign' => $rows->contains(fn (stdClass $s) => $s->harvest_id === null || $s->wine_id !== null || $s->external_grape_id !== null),
            ];
        }

        return $result;
    }

    private function harvestsInScope(AuditScope $scope, int $afterId): Builder
    {
        $query = $this->connection->db()->table('invoice_items as ii')
            ->join('invoices as i', 'i.id', '=', 'ii.invoice_id')
            ->join('harvests as h', 'h.id', '=', 'ii.harvest_id')
            ->whereNotNull('ii.harvest_id')
            ->where('ii.harvest_id', '>', $afterId);
        $this->applyInvoiceScope($query, $scope);
        if ($scope->wineryId !== null) {
            $query->where('h.winery_id', $scope->wineryId);
        }
        if ($scope->harvestId !== null) {
            $query->where('ii.harvest_id', $scope->harvestId);
        }

        return $query;
    }

    private function applyInvoiceScope(Builder $query, AuditScope $scope): void
    {
        if ($scope->sellerId !== null) {
            $query->where('i.user_id', $scope->sellerId);
        }
        if ($scope->invoiceId !== null) {
            $query->where('i.id', $scope->invoiceId);
        }
        if ($scope->from !== null) {
            $query->where('i.created_at', '>=', $scope->from.' 00:00:00');
        }
        if ($scope->to !== null) {
            $query->where('i.created_at', '<=', $scope->to.' 23:59:59');
        }
    }

    /**
     * Pending lines of every invoice on the harvests, whatever the date filter or holder: the
     * reservation the ledger should still hold does not depend on which invoices are reported.
     *
     * @param list<int> $harvestIds
     *
     * @return array<int, list<stdClass>>
     */
    private function pendingItems(array $harvestIds): array
    {
        $rows = $this->connection->db()->table('invoice_items as ii')
            ->join('invoices as i', 'i.id', '=', 'ii.invoice_id')
            ->whereIn('ii.harvest_id', $harvestIds)
            ->where('i.delivery_status', 'pending')
            ->where('i.status', '!=', 'cancelled')
            ->get(['ii.id as item_id', 'ii.harvest_id', 'ii.quantity', 'i.id as invoice_id']);

        return $this->groupBy($rows, 'harvest_id');
    }

    /**
     * Only lines that really have a reserve row (and no unreserve) count, so invoices that
     * pre-date the ledger are not turned into a deficit.
     *
     * @param list<stdClass> $pending
     * @param list<stdClass> $ledger
     *
     * @return array{0: int, 1: int}
     */
    private function expectedReservation(array $pending, array $ledger): array
    {
        $reserved = [];
        foreach ($ledger as $row) {
            if ($row->invoice_item_id !== null && $row->movement_type === 'reserve') {
                $reserved[(int) $row->invoice_item_id] = true;
            }
            if ($row->invoice_item_id !== null && $row->movement_type === 'unreserve') {
                unset($reserved[(int) $row->invoice_item_id]);
            }
        }
        $expected = 0;
        $invoices = [];
        foreach ($pending as $item) {
            if (isset($reserved[(int) $item->item_id])) {
                $expected += StockQuantity::milli($item->quantity);
                $invoices[(int) $item->invoice_id] = true;
            }
        }

        return [$expected, count($invoices)];
    }

    /** @param  list<int>  $harvestIds
     * @return array{0: array<int, array<int, stdClass>>, 1: array<int, array<int, list<stdClass>>>} */
    private function loadInvoices(array $harvestIds, AuditScope $scope): array
    {
        $query = $this->connection->db()->table('invoice_items as ii')
            ->join('invoices as i', 'i.id', '=', 'ii.invoice_id')
            ->whereIn('ii.harvest_id', $harvestIds)
            ->select(['ii.id as item_id', 'ii.harvest_id', 'ii.quantity', 'ii.delivery_status as item_delivery_status',
                'i.id as invoice_id', 'i.user_id', 'i.status', 'i.delivery_status', 'i.invoice_type', 'i.created_at'])
            ->orderBy('ii.id');
        $this->applyInvoiceScope($query, $scope);

        $invoices = [];
        $items = [];
        foreach ($query->get() as $row) {
            $invoices[(int) $row->harvest_id][(int) $row->invoice_id] = $row;
            $items[(int) $row->harvest_id][(int) $row->invoice_id][] = $row;
        }

        return [$invoices, $items];
    }

    /** @param  iterable<stdClass>  $rows
     * @return array<int, list<stdClass>> */
    private function groupBy(iterable $rows, string $column): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row->{$column}][] = $row;
        }

        return $grouped;
    }

    /** @param  list<stdClass>  $rows
     * @return list<stdClass> */
    private function withSoldDeltas(array $rows): array
    {
        $previous = 0;
        foreach ($rows as $row) {
            $sold = StockQuantity::milli($row->sold_qty);
            $row->sold_delta = $sold - $previous;
            $previous = $sold;
        }

        return $rows;
    }
}
