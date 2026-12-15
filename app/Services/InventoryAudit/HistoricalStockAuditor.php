<?php

namespace App\Services\InventoryAudit;

final class HistoricalStockAuditor
{
    public function __construct(
        private readonly SaleAuditReader $reader,
        private readonly SaleGroupClassifier $classifier,
        private readonly HarvestConsistencyChecker $checker,
        private readonly AuditConnection $connection,
    ) {}

    /** @return array<string, mixed> */
    public function audit(AuditScope $scope, int $chunk = 100, AuditLimits $limits = new AuditLimits): array
    {
        $db = $this->connection->db();
        $snapshot = $db->transactionLevel() === 0;
        $startedAt = microtime(true);
        $usageAtStart = memory_get_usage(true);
        $afterId = 0;
        $processed = 0;
        $stopped = null;
        if ($snapshot) {
            $db->unprepared('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        }

        try {
            $report = new AuditReport;
            $containers = [];

            while (($ids = $this->reader->nextHarvestIds($scope, $afterId, min($chunk, $limits->harvestsLeft($processed) ?? $chunk))) !== []) {
                foreach ($this->reader->load($ids, $scope) as $data) {
                    $this->analyse($data, $scope, $report, $containers);
                }
                $afterId = max($ids);
                $processed += count($ids);
                $stopped = $this->stopReason($limits, $processed, $startedAt, $usageAtStart);
                if ($stopped !== null) {
                    break;
                }
            }
            $pending = $stopped === null ? 0 : $this->reader->remainingHarvests($scope, $afterId);
            $this->checkContainers(array_keys($containers), $scope, $report);
        } finally {
            if ($snapshot) {
                $db->unprepared('ROLLBACK');
            }
        }

        return $report->toArray([
            'tool' => 'inventory:audit-historical-stock',
            'executed_at' => now()->toIso8601String(),
            'environment' => app()->environment(),
            'profile' => $this->connection->isIsolated() ? 'isolated' : 'testing',
            'completeness' => $this->completeness($processed, $afterId, $stopped, $pending),
            'read_consistency' => $snapshot ? 'snapshot consistente (REPEATABLE READ, solo lectura)' : 'hereda la transacción abierta del llamante',
        ], $scope);
    }

    private function stopReason(AuditLimits $limits, int $processed, float $startedAt, int $usageAtStart): ?string
    {
        if ($limits->maxHarvests !== null && $processed >= $limits->maxHarvests) {
            return 'max_harvests';
        }

        if ($limits->timeExceeded($startedAt)) {
            return 'max_seconds';
        }

        return $limits->memoryNearLimit($usageAtStart) ? 'memory' : null;
    }

    /** @return array<string, mixed> */
    private function completeness(int $processed, int $lastHarvestId, ?string $stopped, int $pending): array
    {
        if ($stopped === null || $pending === 0) {
            return ['complete' => true, 'harvests_processed' => $processed, 'last_harvest_id_processed' => $lastHarvestId > 0 ? $lastHarvestId : null,
                'notice' => 'Se procesó todo el alcance solicitado.'];
        }

        return ['complete' => false, 'stopped_by' => $stopped, 'harvests_processed' => $processed, 'last_harvest_id_processed' => $lastHarvestId,
            'harvests_pending' => $pending,
            'notice' => 'INFORME INCOMPLETO: se detuvo por un límite de ejecución. Las cifras cubren solo las cosechas con id hasta '.$lastHarvestId
                .' del alcance solicitado y no representan el universo completo; los hallazgos de ocupación de contenedores solo incluyen los contenedores de lo procesado.'];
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
