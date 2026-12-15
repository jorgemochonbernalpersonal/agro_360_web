<?php

namespace Tests\Feature\Commands;

use App\Services\InventoryAudit\AuditReportFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsLegacySaleFootprints;

/**
 * AUD-STOCK-01 · command contract: filters, isolation, environment, read-only guarantee, exports.
 */
class HistoricalStockAuditCommandTest extends TestCase
{
    use BuildsLegacySaleFootprints;
    use RefreshDatabase;

    private const COMMAND = 'inventory:audit-historical-stock';

    private const TABLES = ['harvest_stocks', 'container_histories', 'container_current_states', 'containers', 'invoices', 'invoice_items', 'harvests', 'users'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuditScenario();
    }

    public function test_case_16_filters_narrow_the_scope(): void
    {
        [$first, $firstHarvest] = $this->duplicate();
        [$second] = $this->duplicate();

        $byInvoice = $this->runAudit(['--invoice' => $first->id]);
        $byHarvest = $this->runAudit(['--harvest' => $firstHarvest->id]);
        $byWinery = $this->runAudit(['--winery' => $this->winery->id]);
        $future = $this->runAudit(['--seller' => $this->seller->id, '--from' => now()->addYear()->toDateString()]);
        $onlyDuplicates = $this->runAudit(['--seller' => $this->seller->id, '--category' => ['DUPLICATE_CONFIRMED']]);

        $this->assertSame([$first->id], array_values(array_unique(array_filter(array_column($byInvoice['findings'], 'invoice_id')))));
        $this->assertSame([$firstHarvest->id], array_values(array_unique(array_column($byInvoice['findings'], 'harvest_id'))));
        $this->assertContains($first->id, array_column($byHarvest['findings'], 'invoice_id'));
        $this->assertNotContains($second->id, array_column($byHarvest['findings'], 'invoice_id'));
        $this->assertContains($second->id, array_column($byWinery['findings'], 'invoice_id'));
        $this->assertSame([], $future['findings']);
        $this->assertSame(['DUPLICATE_CONFIRMED'], array_unique(array_column($onlyDuplicates['findings'], 'category')));
        $this->assertSame(2, $onlyDuplicates['summary']['findings_by_category']['DUPLICATE_CONFIRMED']);
    }

    public function test_case_17_other_sellers_data_never_enters_the_report(): void
    {
        $other = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_VITICULTURIST]);
        [$mine] = $this->duplicate();
        [$theirs, $theirHarvest] = $this->duplicate($other);

        $report = $this->runAudit(['--seller' => $this->seller->id]);

        $json = json_encode($report);
        $this->assertSame([$this->seller->id], array_unique(array_column($report['findings'], 'seller_id')));
        $this->assertNotContains($theirs->id, array_column($report['findings'], 'invoice_id'));
        $this->assertNotContains($theirHarvest->id, array_column($report['findings'], 'harvest_id'));
        $this->assertStringNotContainsString($other->email, $json);
        $this->assertContains($mine->id, array_column($report['findings'], 'invoice_id'));
    }

    public function test_case_18_unauthorised_environment_is_rejected_without_leaking_connection_data(): void
    {
        $this->duplicate();
        $original = $this->app['env'];
        $this->app['env'] = 'production';

        $code = Artisan::call(self::COMMAND, ['--seller' => $this->seller->id]);
        $output = Artisan::output();
        $this->app['env'] = $original;

        $this->assertSame(3, $code);
        $this->assertStringContainsString('solo está autorizada', $output);
        $this->assertStringNotContainsString(config('database.connections.mariadb.password') ?: 'never-matches', $output);
        $this->assertStringNotContainsString('127.0.0.1', $output);
    }

    public function test_case_18_unauthorised_database_name_is_rejected(): void
    {
        $connection = DB::connection();
        $original = $connection->getDatabaseName();
        $connection->setDatabaseName('agro365_produccion');

        try {
            $code = Artisan::call(self::COMMAND, ['--seller' => $this->seller->id]);
        } finally {
            $connection->setDatabaseName($original);
        }

        $this->assertSame(3, $code);
    }

    public function test_case_19_the_audit_issues_only_select_statements_and_changes_no_data(): void
    {
        $this->duplicate();
        $before = $this->snapshot();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower(ltrim($query->sql));
        });

        $this->runAudit(['--seller' => $this->seller->id]);
        $this->runAudit(['--winery' => $this->winery->id]);

        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertStringStartsWith('select', $sql);
            $this->assertStringNotContainsString('for update', $sql);
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_command_has_no_repair_style_option(): void
    {
        $options = array_keys(Artisan::all()[self::COMMAND]->getDefinition()->getOptions());

        foreach (['repair', 'fix', 'apply', 'force', 'write', 'reconcile', 'delete'] as $forbidden) {
            $this->assertNotContains($forbidden, $options);
        }
    }

    public function test_case_20_json_export_is_structured_private_and_never_overwrites(): void
    {
        [$invoice] = $this->duplicate();
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aud-stock-'.uniqid().'.json';

        try {
            $code = Artisan::call(self::COMMAND, ['--seller' => $this->seller->id, '--format' => 'json', '--output' => $path]);
            $again = Artisan::call(self::COMMAND, ['--seller' => $this->seller->id, '--format' => 'json', '--output' => $path]);
            $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            @unlink($path);
        }

        $this->assertSame(0, $code);
        $this->assertSame(2, $again);
        $this->assertSame('400.000', $decoded['summary']['confirmed_quantities_kg']['ledger']);
        $this->assertContains($invoice->id, array_column($decoded['findings'], 'invoice_id'));
        $this->assertStringNotContainsString('@', json_encode($decoded['findings']));
        $this->assertArrayNotHasKey('email', $decoded['findings'][0]);
    }

    public function test_case_20_csv_requires_a_path_and_neutralises_spreadsheet_formulas(): void
    {
        $this->duplicate();

        $this->assertSame(2, Artisan::call(self::COMMAND, ['--seller' => $this->seller->id, '--format' => 'csv']));

        $report = ['findings' => [['category' => 'X', 'reason' => '=HYPERLINK("http://x")', 'recommendation' => '+cmd', 'code' => '@a', 'certainty' => '-1']]];
        $csv = (new AuditReportFormatter)->toCsv($report);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+cmd", $csv);
        $this->assertStringContainsString("'@a", $csv);
        $this->assertStringContainsString("'-1", $csv);
    }

    public function test_case_20_csv_file_has_one_row_per_finding(): void
    {
        $this->duplicate();
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'aud-stock-'.uniqid().'.csv';

        try {
            $code = Artisan::call(self::COMMAND, ['--seller' => $this->seller->id, '--format' => 'csv', '--output' => $path]);
            $lines = file($path, FILE_IGNORE_NEW_LINES);
        } finally {
            @unlink($path);
        }

        $this->assertSame(0, $code);
        $this->assertStringStartsWith('category,code,certainty', $lines[0]);
        $this->assertCount(1 + 3, $lines);
        $this->assertStringContainsString('DUPLICATE_CONFIRMED,DOUBLE_LEDGER_SALE,confirmed', implode("\n", $lines));
    }

    public function test_output_inside_public_is_refused(): void
    {
        $this->duplicate();
        $path = public_path('aud-stock-'.uniqid().'.json');

        $code = Artisan::call(self::COMMAND, ['--seller' => $this->seller->id, '--format' => 'json', '--output' => $path]);

        $this->assertSame(2, $code);
        $this->assertFileDoesNotExist($path);
    }

    public function test_case_22_batches_neither_lose_nor_duplicate_harvests(): void
    {
        $invoices = [];
        foreach (range(1, 7) as $ignored) {
            $invoices[] = $this->duplicate()[0]->id;
        }

        $small = $this->runAudit(['--seller' => $this->seller->id, '--chunk' => 2]);
        $large = $this->runAudit(['--seller' => $this->seller->id, '--chunk' => 500]);

        $this->assertSame(7, $small['summary']['harvests_analyzed']);
        $duplicates = array_filter($small['findings'], fn ($f) => $f['category'] === 'DUPLICATE_CONFIRMED');
        $this->assertEqualsCanonicalizing($invoices, array_column($duplicates, 'invoice_id'));
        $this->assertCount(21, $small['findings']);
        $this->assertSame($large['findings'], $small['findings']);
        $this->assertSame($large['summary'], $small['summary']);
        $this->assertSame('2800.000', $small['summary']['confirmed_quantities_kg']['ledger']);
    }

    public function test_case_24_two_runs_reach_the_same_conclusions(): void
    {
        $this->duplicate();
        $this->duplicate();

        $first = $this->runAudit(['--seller' => $this->seller->id]);
        $second = $this->runAudit(['--seller' => $this->seller->id]);

        $this->assertSame($first['findings'], $second['findings']);
        $this->assertSame($first['summary'], $second['summary']);
    }

    public function test_invalid_arguments_exit_with_code_2_and_never_run_the_audit(): void
    {
        $cases = [
            [],
            ['--seller' => 'abc'],
            ['--seller' => '0'],
            ['--seller' => '1', '--from' => '2025-13-40'],
            ['--seller' => '1', '--from' => '2026-02-01', '--to' => '2026-01-01'],
            ['--seller' => '1', '--category' => ['NOPE']],
            ['--seller' => '1', '--chunk' => '0'],
            ['--seller' => '1', '--format' => 'xml'],
            ['--seller' => '1', '--output' => 'x.json'],
        ];

        foreach ($cases as $options) {
            $this->assertSame(2, Artisan::call(self::COMMAND, $options), json_encode($options));
        }
    }

    public function test_findings_do_not_change_the_exit_code_unless_asked(): void
    {
        $this->duplicate();

        $this->assertSame(0, Artisan::call(self::COMMAND, ['--seller' => $this->seller->id]));
        $this->assertSame(10, Artisan::call(self::COMMAND, ['--seller' => $this->seller->id, '--fail-on-findings' => true]));
    }

    public function test_console_output_lists_confirmed_and_estimated_quantities_separately(): void
    {
        $this->duplicate();

        Artisan::call(self::COMMAND, ['--seller' => $this->seller->id]);
        $output = Artisan::output();

        $this->assertStringContainsString('Confirmado (kg): ledger 400.000', $output);
        $this->assertStringContainsString('Estimado (kg, NO confirmado)', $output);
        $this->assertStringContainsString('DOUBLE_LEDGER_SALE', $output);
    }

    /** @return array{0: \App\Models\Invoice, 1: \App\Models\Harvest} */
    private function duplicate(?\App\Models\User $seller = null): array
    {
        $harvest = $this->auditHarvest();
        $invoice = $this->saleInvoice([[$harvest, 400]], $seller);
        $this->saleInvoice([[$harvest, 400]], $seller);
        $this->deliverLegacy($invoice);

        return [$invoice, $harvest];
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $result = [];
        foreach (self::TABLES as $table) {
            $result[$table] = md5(DB::table($table)->orderBy('id')->get()->toJson());
        }

        return $result;
    }
}
