<?php

namespace App\Services\InventoryAudit;

use Illuminate\Support\Facades\DB;

final class HistoricalStockAuditor
{
    public function __construct(
        private readonly SaleAuditReader $reader,
        private readonly SaleGroupClassifier $classifier,
        private readonly HarvestConsistencyChecker $checker,
    ) {}

    /** @return array<string, mixed> */
    public function audit(AuditScope $scope, int $chunk = 100): array
    {
        $snapshot = DB::transactionLevel() === 0;
        if ($snapshot) {
            DB::unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        }

        try {
            $report = new AuditReport;
            $containers = [];
            $afterId = 0;

            while (($ids = $this->reader->nextHarvestIds($scope, $afterId, $chunk)) !== []) {
                foreach ($this->reader->load($ids, $scope) as $data) {
                    $this->analyse($data, $scope, $report, $containers);
                }
                $afterId = max($ids);
            }
            $this->checkContainers(array_keys($containers), $scope, $report);
        } finally {
            if ($snapshot) {
                DB::unprepared('ROLLBACK');
            }
        }

        return $report->toArray([
            'tool' => 'inventory:audit-historical-stock',
            'executed_at' => now()->toIso8601String(),
            'environment' => app()->environment(),
            'read_consistency' => $snapshot ? 'snapshot consistente (REPEATABLE READ, solo lectura)' : 'hereda la transacción abierta del llamante',
        ], $scope);
    }

    /** @param array<int, true> $containers */
    private function analyse(HarvestAuditData $data, AuditScope $scope, AuditReport $report, array &$containers): void
    {
        $evidence = HarvestEvidence::from($data);
        $report->recordHarvest(count($data->ledger) + count($data->histories), array_keys($data->invoices));

        foreach ($data->invoices as $invoice) {
            $this->keep($this->classifier->classify($data, $evidence, $invoice), $scope, $report);
        }
        foreach ($this->checker->check($data, $evidence) as $finding) {
            $this->keep($finding, $scope, $report);
        }
        foreach ($data->states as $state) {
            $containers[(int) $state->container_id] = true;
        }
    }

    /** @param list<int> $containerIds */
    private function checkContainers(array $containerIds, AuditScope $scope, AuditReport $report): void
    {
        foreach ($this->reader->containerOccupancy($containerIds) as $id => $occupancy) {
            $difference = $occupancy['used'] - $occupancy['states'];
            if ($occupancy['foreign'] || abs($difference) <= 10) {
                continue;
            }
            $this->keep(new Finding(FindingCategory::StockInconsistency, 'CONTAINER_OCCUPANCY_MISMATCH', Certainty::Probable,
                'La ocupación del contenedor ('.StockQuantity::kg($occupancy['used']).' kg) no coincide con la suma de los estados de sus cosechas ('.StockQuantity::kg($occupancy['states']).' kg).',
                'Revisar el contenedor con un inventario físico; otros flujos también modifican used_capacity.',
                containerId: $id, physicalDifferenceMilli: $difference,
                limitations: ['Contenedores compartidos: se compara el agregado, no se atribuye a una cosecha.']), $scope, $report);
        }
    }

    private function keep(Finding $finding, AuditScope $scope, AuditReport $report): void
    {
        if ($scope->wants($finding->category)) {
            $report->add($finding);
        }
    }
}
