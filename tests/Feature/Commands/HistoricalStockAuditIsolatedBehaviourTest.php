<?php

namespace Tests\Feature\Commands;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\AuditLab;
use Tests\Support\SyntheticAuditDataset;
use Tests\TestCase;
use Tests\Traits\UsesAuditLab;

/**
 * AUD-STOCK-02A · classification at volume, snapshot, interruptions, limits and exports on the disposable MariaDB.
 */
class HistoricalStockAuditIsolatedBehaviourTest extends TestCase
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

    public function test_varied_synthetic_history_is_classified_as_the_independent_reference_expects(): void
    {
        $dataset = $this->seedDataset(150, 11);
        $report = $this->report(['--chunk' => 20]);

        $expected = array_map(function ($codes) {
            sort($codes);

            return $codes;
        }, array_filter($dataset->expected));
        ksort($expected);
        $this->assertSame($expected, $this->codesByHarvest($report));

        $count = fn (string $type) => $dataset->archetypes[$type] ?? 0;
        $this->assertSame($count('double_ledger') + $count('deficit_three') + $count('no_physical'), $report['summary']['findings_by_category']['DUPLICATE_CONFIRMED']);
        $this->assertEquals(400 * $count('double_ledger') + 300 * $count('deficit_three') + 400 * $count('no_physical'), $report['summary']['confirmed_quantities_kg']['ledger']);
        $this->assertEquals(400 * $count('double_ledger') + 300 * $count('deficit_three'), $report['summary']['reservation_deficit_kg']);
        $this->assertEquals(400 * $count('no_physical'), $report['summary']['confirmed_quantities_kg']['physical'], 'solo las entregas sin salida física dejan exceso en el contenedor');
        $this->assertSame($count('no_physical'), count(array_filter($report['findings'], fn ($f) => $f['code'] === 'LEDGER_SALE_PHYSICAL_NOT_REMOVED')));
        $this->assertSame([], array_filter($report['findings'], fn ($f) => $f['code'] === 'SALE_CONFIRMED_ONCE' && $f['category'] !== 'LEGITIMATE_OPERATION'), 'ventas legítimas iguales no son duplicidad');
    }

    public function test_the_logical_result_does_not_depend_on_the_batch_size(): void
    {
        $this->seedDataset(120, 5);
        $results = [];
        foreach ([1, 7, 50, 100, 250, 500] as $chunk) {
            $report = $this->report(['--chunk' => $chunk]);
            unset($report['meta']['executed_at']);
            $results[$chunk] = $report;
        }

        foreach ($results as $chunk => $report) {
            $this->assertEquals($results[100], $report, "lote $chunk");
        }
    }

    public function test_the_snapshot_keeps_the_report_consistent_while_another_account_changes_the_data(): void
    {
        $this->seedDataset(30, 3);
        $baseline = $this->report(['--chunk' => 3]);
        $mutated = false;
        $seedDb = AuditLab::seed();
        DB::connection('inventory_audit')->listen(function ($query) use (&$mutated, $seedDb) {
            static $reads = 0;
            if (str_contains($query->sql, 'from `harvest_stocks`') && ++$reads === 3) {
                $seedDb->table('harvest_stocks')->where('harvest_id', '>', 0)->update(['sold_qty' => 777, 'quantity_after' => 1]);
                $seedDb->table('invoices')->update(['delivery_status' => 'pending']);
                $seedDb->table('container_histories')->delete();
                $mutated = true;
            }
        });

        $during = $this->report(['--chunk' => 3]);

        $this->assertTrue($mutated, 'la modificación concurrente debe haberse producido a mitad de la auditoría');
        $this->assertSame(0, (int) $seedDb->table('container_histories')->count(), 'el cambio es real y visible fuera del snapshot');
        unset($baseline['meta']['executed_at'], $during['meta']['executed_at']);
        $this->assertEquals($baseline, $during);
        $after = $this->report();
        $this->assertNotEquals($baseline['summary'], $after['summary'], 'una auditoría posterior sí ve el cambio');
    }

    public function test_an_exception_in_the_middle_of_the_run_rolls_the_transaction_back(): void
    {
        $this->seedDataset(20, 4);
        DB::connection('inventory_audit')->listen(function ($query) {
            static $reads = 0;
            if (str_contains($query->sql, 'from `harvest_stocks`') && ++$reads === 2) {
                throw new RuntimeException('fallo simulado');
            }
        });

        [$code, $output] = $this->audit(['--chunk' => 2]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Error técnico', $output);
        $this->assertStringNotContainsString('fallo simulado', $output);
        $this->assertSame(0, (int) DB::connection('inventory_audit')->selectOne('SELECT @@in_transaction AS t')->t);
    }

    public function test_an_execution_limit_marks_the_report_as_incomplete_everywhere(): void
    {
        $dataset = $this->seedDataset(60, 9);
        $total = $this->report()['meta']['completeness']['harvests_processed'];
        $this->assertSame($dataset->rows['harvests'] - $dataset->archetypes['no_sales'], $total);

        [$code, $output] = $this->audit(['--max-harvests' => 10, '--chunk' => 4]);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(11, $code);
        $this->assertSame(0, $this->openTransactions(), 'el l�mite dej� una transacci�n abierta');
        $this->assertFalse($report['meta']['completeness']['complete']);
        $this->assertSame(10, $report['meta']['completeness']['harvests_processed']);
        $this->assertSame($total - 10, $report['meta']['completeness']['harvests_pending']);
        $this->assertSame('max_harvests', $report['meta']['completeness']['stopped_by']);
        $this->assertSame(10, $report['summary']['harvests_analyzed']);
        $this->assertStringContainsString('INFORME INCOMPLETO', $report['meta']['completeness']['notice']);

        $csv = sys_get_temp_dir().DIRECTORY_SEPARATOR.'audit02a_'.bin2hex(random_bytes(4)).'.csv';
        Artisan::call(self::COMMAND, ['--profile' => 'isolated', '--winery' => 500, '--max-harvests' => 10, '--format' => 'csv', '--output' => $csv]);
        $this->assertStringContainsString('REPORT_INCOMPLETE', (string) file_get_contents($csv));
        unlink($csv);

        Artisan::call(self::COMMAND, ['--profile' => 'isolated', '--winery' => 500, '--max-harvests' => 10]);
        $this->assertStringContainsString('INFORME INCOMPLETO', Artisan::output());
        $this->assertSame(0, Artisan::call(self::COMMAND, ['--profile' => 'isolated', '--winery' => 500, '--max-harvests' => $total, '--format' => 'json']), 'un límite no alcanzado no marca incompleto');
    }

    public function test_the_time_limit_is_cooperative_between_batches_marks_the_report_incomplete_and_closes_the_transaction(): void
    {
        $this->seedDataset(1200, 3);

        $started = microtime(true);
        [$code, $output] = $this->audit(['--chunk' => 1, '--max-seconds' => 1]);
        $elapsed = microtime(true) - $started;
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(11, $code);
        $this->assertSame('max_seconds', $report['meta']['completeness']['stopped_by']);
        $this->assertFalse($report['meta']['completeness']['complete']);
        $this->assertGreaterThan(0, $report['meta']['completeness']['harvests_pending']);
        $this->assertSame(0, $this->openTransactions());
        $this->assertLessThan(15, $elapsed, 'el l�mite se comprueba entre lotes, no a mitad de consulta');
    }

    public function test_invalid_limits_are_rejected_and_no_option_can_repair_or_widen_the_target(): void
    {
        foreach (['--max-harvests' => '0', '--max-seconds' => 'abc'] as $option => $value) {
            $this->assertSame(2, Artisan::call(self::COMMAND, ['--profile' => 'isolated', '--winery' => 500, $option => $value]));
        }
        $this->assertSame(2, Artisan::call(self::COMMAND, ['--profile' => 'otro', '--winery' => 500]));

        $options = array_keys(Artisan::all()[self::COMMAND]->getDefinition()->getOptions());
        $this->assertSame([], preg_grep('/repair|fix|apply|force|yes|connection|database|host|target|whole/', $options));
    }

    public function test_exports_never_overwrite_never_leave_partial_files_and_skip_public(): void
    {
        $this->seedDataset(10, 2);
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'audit02a_'.bin2hex(random_bytes(4));
        mkdir($directory);
        $existing = $directory.DIRECTORY_SEPARATOR.'informe.json';
        file_put_contents($existing, 'ORIGINAL');

        [$code, $output] = $this->audit(['--output' => $existing]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('no se sobrescriben', $output);
        $this->assertSame('ORIGINAL', file_get_contents($existing));
        $this->assertSame(['.', '..', 'informe.json'], scandir($directory), 'no queda ningún .partial');

        $fresh = $directory.DIRECTORY_SEPARATOR.'nuevo.json';
        $this->audit(['--output' => $fresh]);
        $this->assertJson((string) file_get_contents($fresh));
        $this->assertSame(['.', '..', 'informe.json', 'nuevo.json'], scandir($directory));

        [$publicCode] = $this->audit(['--output' => public_path('audit02a_no.json')]);
        $this->assertSame(2, $publicCode);
        $this->assertFileDoesNotExist(public_path('audit02a_no.json'));

        $link = $directory.DIRECTORY_SEPARATOR.'enlace.json';
        if (@symlink($directory.DIRECTORY_SEPARATOR.'no-existe.json', $link)) {
            $this->assertSame(2, $this->audit(['--output' => $link])[0]);
            $this->assertFileDoesNotExist($directory.DIRECTORY_SEPARATOR.'no-existe.json');
            unlink($link);
        }
        $shortcut = $directory.DIRECTORY_SEPARATOR.'atajo';
        $made = PHP_OS_FAMILY === 'Windows'
            ? (exec('cmd /c mklink /J '.escapeshellarg($shortcut).' '.escapeshellarg(public_path()).' 2>&1', $ignored, $status) !== false && $status === 0)
            : @symlink(public_path(), $shortcut);
        if ($made) {
            $this->assertSame(2, $this->audit(['--output' => $shortcut.DIRECTORY_SEPARATOR.'audit02a_atajo.json'])[0], 'un enlace de directorio hacia public/ debe rechazarse');
            $this->assertFileDoesNotExist(public_path('audit02a_atajo.json'));
            @rmdir($shortcut) || @unlink($shortcut);
        }
        array_map('unlink', glob($directory.DIRECTORY_SEPARATOR.'*.json'));
        rmdir($directory);
    }

    public function test_sellers_and_wineries_do_not_leak_into_each_others_reports(): void
    {
        AuditLab::provision();
        AuditLab::useAsAuditTarget();
        $dataset = new SyntheticAuditDataset(AuditLab::seed(), 21, wineries: 3);
        $dataset->generate(90);
        $seedDb = AuditLab::seed();

        $bySeller = $this->report(['--winery' => null, '--seller' => 3]);
        $ownInvoices = $seedDb->table('invoices')->where('user_id', 3)->pluck('id')->all();
        $this->assertNotEmpty($bySeller['findings']);
        foreach ($bySeller['findings'] as $finding) {
            $this->assertSame(3, $finding['seller_id']);
            $this->assertTrue($finding['invoice_id'] === null || in_array($finding['invoice_id'], $ownInvoices, true));
        }

        $byWinery = $this->report(['--winery' => 501]);
        $ownHarvests = $seedDb->table('harvests')->where('winery_id', 501)->pluck('id')->all();
        foreach ($byWinery['findings'] as $finding) {
            $this->assertTrue($finding['harvest_id'] === null || in_array($finding['harvest_id'], $ownHarvests, true));
        }
        $this->assertSame(count(array_filter($ownHarvests, fn ($id) => $seedDb->table('invoice_items')->where('harvest_id', $id)->exists())), $byWinery['summary']['harvests_analyzed']);
    }

    private function openTransactions(): int
    {
        return (int) DB::connection('inventory_audit')->selectOne('SELECT @@in_transaction AS t')->t;
    }

    /** @return array<int, list<string>> harvest id => sorted codes of everything that is not a legitimate operation */
    private function codesByHarvest(array $report): array
    {
        $codes = [];
        foreach ($report['findings'] as $finding) {
            if ($finding['category'] !== 'LEGITIMATE_OPERATION' && $finding['harvest_id'] !== null) {
                $codes[$finding['harvest_id']][] = $finding['code'];
            }
        }
        array_walk($codes, fn (&$list) => sort($list));
        ksort($codes);

        return $codes;
    }
}
