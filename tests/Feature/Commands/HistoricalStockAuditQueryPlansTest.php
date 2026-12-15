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
 * AUD-STOCK-02A · EXPLAIN of every statement the audit issues (plain EXPLAIN: it does not run them),
 * on synthetic data of AUDIT_PLAN_HARVESTS harvests (default 2000). Plans go to AUDIT_PERF_METRICS_FILE.
 */
#[Group('audit-performance')]
class HistoricalStockAuditQueryPlansTest extends TestCase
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

    public function test_every_statement_of_the_audit_has_an_indexed_plan(): void
    {
        $dataset = new SyntheticAuditDataset(AuditLab::seed(), 42);
        $dataset->generate((int) env('AUDIT_PLAN_HARVESTS', 2000));
        foreach (['harvests', 'invoices', 'invoice_items', 'harvest_stocks', 'container_histories', 'container_current_states', 'containers'] as $table) {
            AuditLab::admin()->select('ANALYZE TABLE `'.AuditLab::DATABASE."`.`{$table}`");
        }

        app(AuditConnection::class)->useIsolated();
        $statements = [];
        app(AuditConnection::class)->db()->listen(function ($query) use (&$statements) {
            $shape = preg_replace('/\?(, \?)+/', '?…', $query->sql);
            $statements[$shape] ??= [$query->sql, $query->bindings];
        });
        $scopes = [new AuditScope(wineryId: 500), new AuditScope(sellerId: 3, from: '2025-10-01', to: '2026-06-30'), new AuditScope(harvestId: 10), new AuditScope(invoiceId: 20)];
        foreach ($scopes as $scope) {
            app(HistoricalStockAuditor::class)->audit($scope, 100);
        }
        app(AuditConnection::class)->reset();

        $plans = [];
        foreach (array_filter($statements, fn ($s) => stripos(ltrim($s[0]), 'select') === 0) as $shape => [$sql, $bindings]) {
            $plan = AuditLab::seed()->select('EXPLAIN '.$sql, $bindings);
            $plans[] = ['sql' => $shape, 'plan' => array_map(fn ($r) => array_intersect_key((array) $r, array_flip(['table', 'type', 'key', 'rows', 'Extra'])), $plan)];
        }

        $this->assertNotEmpty($plans);
        if (($file = env('AUDIT_PERF_METRICS_FILE')) !== null) {
            file_put_contents($file, json_encode(['plans_for_harvests' => $dataset->rows['harvests'], 'plans' => $plans], JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND);
        }
    }
}
