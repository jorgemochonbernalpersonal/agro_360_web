<?php

namespace Tests\Feature\Commands;

use App\Services\InventoryAudit\AuditConnection;
use App\Services\InventoryAudit\AuditReportFormatter;
use App\Services\InventoryAudit\AuditScope;
use App\Services\InventoryAudit\HistoricalStockAuditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AuditLab;
use Tests\Support\SyntheticAuditDataset;
use Tests\TestCase;
use Tests\Traits\UsesAuditLab;

/**
 * AUD-STOCK-02A · volume measurements on synthetic data only. Scales come from AUDIT_PERF_SCALES
 * (default 100); metrics are appended as JSON lines to AUDIT_PERF_METRICS_FILE when it is set.
 * Audit time excludes data generation and PHPUnit boot.
 */
#[Group('audit-performance')]
class HistoricalStockAuditPerformanceTest extends TestCase
{
    use RefreshDatabase;
    use UsesAuditLab;

    protected function setUp(): void
    {
        parent::setUp();
        ini_set('memory_limit', '2G');
        $this->setUpAuditLab();
    }

    protected function tearDown(): void
    {
        $this->tearDownAuditLab();
        parent::tearDown();
    }

    /** @return list<array{int}> */
    public static function scales(): array
    {
        return array_map(fn ($n) => [(int) $n], explode(',', (string) env('AUDIT_PERF_SCALES', '100')));
    }

    /** @dataProvider scales */
    #[\PHPUnit\Framework\Attributes\DataProvider('scales')]
    public function test_audit_cost_at_scale_and_reference_results(int $harvests): void
    {
        $generation = hrtime(true);
        $dataset = new SyntheticAuditDataset(AuditLab::seed(), 42);
        $dataset->generate($harvests);
        $generationSeconds = round((hrtime(true) - $generation) / 1e9, 2);
        $db = AuditLab::seed();
        $tables = ['harvests', 'invoices', 'invoice_items', 'harvest_stocks', 'container_histories', 'container_current_states', 'containers'];
        $counts = array_combine($tables, array_map(fn ($t) => $db->table($t)->count(), $tables));

        $runs = [];
        foreach ($harvests >= 1000 ? [50, 100, 250, 500] : [100] as $chunk) {
            $runs[$chunk] = $this->measure($chunk);
        }

        $reference = $runs[100]['report'];
        $codes = [];
        foreach ($reference['findings'] as $f) {
            $f['category'] !== 'LEGITIMATE_OPERATION' && $f['harvest_id'] !== null && $codes[$f['harvest_id']][] = $f['code'];
        }
        array_walk($codes, fn (&$l) => sort($l));
        ksort($codes);
        $expected = array_map(function ($l) {
            sort($l);

            return $l;
        }, array_filter($dataset->expected));
        ksort($expected);
        $this->assertSame($expected, $codes, 'el resultado coincide con la referencia independiente a esta escala');
        foreach ($runs as $run) {
            $this->assertTrue($run['complete']);
            unset($run['report']['meta']['executed_at'], $reference['meta']['executed_at']);
            $this->assertEquals($reference, $run['report'], 'mismo resultado lógico con lote '.$run['chunk']);
        }

        if (($file = env('AUDIT_PERF_METRICS_FILE')) !== null) {
            file_put_contents($file, json_encode(['scale_harvests' => $harvests, 'generation_seconds' => $generationSeconds, 'rows' => $counts,
                'archetypes' => $dataset->archetypes, 'runs' => array_values(array_map(fn ($r) => array_diff_key($r, ['report' => 1]), $runs))], JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND);
        }
    }

    /** @return array<string, mixed> */
    private function measure(int $chunk): array
    {
        app(AuditConnection::class)->useIsolated();
        $db = app(AuditConnection::class)->db();
        $queries = 0;
        $db->listen(function () use (&$queries) {
            $queries++;
        });
        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        $start = hrtime(true);
        $report = app(HistoricalStockAuditor::class)->audit(new AuditScope(wineryId: 500), $chunk);
        $seconds = (hrtime(true) - $start) / 1e9;
        $peak = memory_get_peak_usage() - $baseline;
        app(AuditConnection::class)->reset();
        $formatter = new AuditReportFormatter;

        return ['chunk' => $chunk, 'seconds' => round($seconds, 3), 'peak_memory_mb' => round($peak / 1048576, 1), 'queries' => $queries,
            'json_bytes' => strlen($formatter->toJson($report)), 'csv_bytes' => strlen($formatter->toCsv($report)),
            'findings' => count($report['findings']), 'complete' => $report['meta']['completeness']['complete'], 'report' => $report];
    }
}
