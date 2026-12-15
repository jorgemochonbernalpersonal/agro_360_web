<?php

namespace Tests\Feature\Commands;

use App\Services\InventoryAudit\AuditConnection;
use App\Services\InventoryAudit\AuditScope;
use App\Services\InventoryAudit\HistoricalStockAuditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AuditLab;
use Tests\Support\SyntheticAuditDataset;
use Tests\TestCase;
use Tests\Traits\UsesAuditLab;

/**
 * AUD-STOCK-02A Â· temporary try-out, inside the disposable lab only, of the proposed index invoice_items(harvest_id, invoice_id).
 * No migration exists: the index is created on the lab copy and disappears with it. Metrics go to AUDIT_PERF_METRICS_FILE.
 */
#[Group('audit-performance')]
class HistoricalStockAuditIndexProposalTest extends TestCase
{
    use RefreshDatabase;
    use UsesAuditLab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuditLab();
    }

    protected function tearDown(): void
    {
        $this->tearDownAuditLab();
        parent::tearDown();
    }

    public function test_the_proposed_index_changes_the_plan_and_never_the_result(): void
    {
        $dataset = new SyntheticAuditDataset(AuditLab::seed(), 42);
        $dataset->generate((int) env('AUDIT_INDEX_HARVESTS', 10000));
        $this->analyze();
        $without = $this->measure();

        AuditLab::seed()->unprepared('CREATE INDEX audit_try_items_harvest_invoice ON invoice_items (harvest_id, invoice_id)');
        $this->analyze();
        $with = $this->measure();

        $this->assertEquals($without['report'], $with['report'], 'el índice cambió el resultado');
        $keys = array_column(array_filter($with['plan'], fn ($row) => ($row['table'] ?? null) === 'ii'), 'key');
        if (($file = env('AUDIT_PERF_METRICS_FILE')) !== null) {
            unset($without['report'], $with['report']);
            file_put_contents($file, json_encode(['index_try_harvests' => $dataset->rows['harvests'], 'without' => $without, 'with' => $with], JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND);
        }
        $this->assertNotEmpty($keys);
    }

    /** @return array{report: array<string, mixed>, plan: list<array<string, mixed>>, seconds: list<float>, discovery_ms: float} */
    private function measure(): array
    {
        $connection = app(AuditConnection::class);
        $connection->useIsolated();
        $discovery = null;
        $discoveryMs = 0.0;
        $connection->db()->listen(function ($query) use (&$discovery, &$discoveryMs) {
            if (str_contains($query->sql, 'distinct') && str_contains($query->sql, '`invoice_items`') && str_contains($query->sql, 'limit')) {
                $discovery ??= [$query->sql, $query->bindings];
                $discoveryMs += $query->time;
            }
        });
        $seconds = [];
        $report = null;
        foreach ([1, 2] as $run) {
            $discoveryMs = 0.0;
            $started = microtime(true);
            $report = app(HistoricalStockAuditor::class)->audit(new AuditScope(wineryId: 500), 100);
            $seconds[] = round(microtime(true) - $started, 3);
        }
        $connection->reset();
        unset($report['meta']['executed_at']);
        $plan = array_map(fn ($r) => array_intersect_key((array) $r, array_flip(['table', 'type', 'key', 'rows', 'Extra'])), AuditLab::seed()->select('EXPLAIN '.$discovery[0], $discovery[1]));

        return ['report' => $report, 'plan' => $plan, 'seconds' => $seconds, 'discovery_ms' => round($discoveryMs, 1)];
    }

    private function analyze(): void
    {
        AuditLab::admin()->select('ANALYZE TABLE `'.AuditLab::DATABASE.'`.`invoice_items`');
    }
}
