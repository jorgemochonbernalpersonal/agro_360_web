<?php

namespace Tests\Feature\Commands;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AuditLab;
use Tests\TestCase;
use Tests\Traits\BuildsLegacySaleFootprints;
use Tests\Traits\UsesAuditLab;

/**
 * AUD-STOCK-02A · isolated profile against a disposable MariaDB (needs AUDIT_LAB_ADMIN_PASSWORD; skipped otherwise).
 */
class HistoricalStockAuditIsolatedProfileTest extends TestCase
{
    use BuildsLegacySaleFootprints;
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

    public function test_the_isolated_profile_is_disabled_by_default_and_never_reaches_business_tables(): void
    {
        $this->seedDataset(5);
        config(['inventory_audit.enabled' => false]);
        DB::connection('inventory_audit')->enableQueryLog();

        [$code, $output] = $this->audit([]);

        $this->assertSame(3, $code);
        $this->assertStringContainsString('deshabilitado', $output);
        $this->assertSame([], DB::connection('inventory_audit')->getQueryLog());
    }

    public function test_the_testing_profile_still_works_and_is_the_default(): void
    {
        $this->setUpAuditScenario();
        $code = Artisan::call(self::COMMAND, ['--seller' => $this->seller->id, '--format' => 'json']);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(0, $code);
        $this->assertSame('testing', $report['meta']['profile']);
        $this->assertTrue($report['meta']['completeness']['complete']);
    }

    public function test_an_unconfigured_or_wrong_connection_is_rejected_without_falling_back_to_the_main_one(): void
    {
        $this->setUpAuditScenario();
        $this->auditHarvest();
        foreach ([
            'unconfigured' => ['database.connections.inventory_audit' => ['driver' => 'mariadb', 'host' => null, 'port' => null, 'database' => null, 'username' => null]],
            'unreachable port' => ['database.connections.inventory_audit.port' => '1', 'inventory_audit.allowed_targets' => ['127.0.0.1:1/audit_lab_copy/'.AuditLab::account('ro', AuditLab::DATABASE)]],
            'wrong database' => ['database.connections.inventory_audit.database' => 'audit_lab_missing'],
        ] as $label => $override) {
            AuditLab::useAsAuditTarget();
            config($override);
            DB::purge('inventory_audit');
            DB::connection()->enableQueryLog();
            DB::connection()->flushQueryLog();

            [$code] = $this->audit([]);

            $this->assertSame(3, $code, $label);
            $this->assertSame([], DB::connection()->getQueryLog(), "$label: la conexión principal no debe recibir consultas");
        }
    }

    public function test_targets_outside_the_authorised_conditions_are_rejected(): void
    {
        $main = config('database.connections.'.config('database.default'));
        $cases = [
            'not on the list' => ['inventory_audit.allowed_targets' => ['127.0.0.1:3309/audit_lab_copy/otro']],
            'remote host' => ['database.connections.inventory_audit.host' => '10.0.0.5', 'inventory_audit.allowed_targets' => ['10.0.0.5:3309/audit_lab_copy/'.AuditLab::account('ro', AuditLab::DATABASE)]],
            'same account as the application' => ['database.connections.inventory_audit.username' => $main['username'], 'inventory_audit.allowed_targets' => ["127.0.0.1:3309/audit_lab_copy/{$main['username']}"]],
            'production environment' => [],
        ];
        foreach ($cases as $label => $override) {
            AuditLab::useAsAuditTarget();
            config($override);
            DB::purge('inventory_audit');
            $label === 'production environment' && $this->app['env'] = 'production';

            [$code] = $this->audit([]);

            $this->assertSame(3, $code, $label);
            $this->app['env'] = 'testing';
        }
    }

    public function test_a_database_without_the_copy_marker_is_rejected(): void
    {
        AuditLab::provision(AuditLab::OTHER, marker: false);
        AuditLab::useAsAuditTarget(AuditLab::OTHER);

        [$code, $output] = $this->audit([]);

        $this->assertSame(3, $code);
        $this->assertStringContainsString('audit_copy_marker', $output);
    }

    public function test_accounts_that_can_write_or_hold_roles_are_rejected(): void
    {
        foreach (['SELECT, INSERT' => 'audit_w1', 'ALL PRIVILEGES' => 'audit_w2', 'SELECT, DELETE' => 'audit_w3'] as $privileges => $user) {
            AuditLab::useAsAuditTarget(AuditLab::DATABASE, $user, AuditLab::createAccount($user, $privileges));

            [$code, $output] = $this->audit([]);

            $this->assertSame(3, $code, $privileges);
            $this->assertStringContainsString('permisos distintos de lectura', $output);
        }
    }

    public function test_global_other_database_table_role_and_grant_option_privileges_are_rejected(): void
    {
        $admin = AuditLab::admin();
        $db = AuditLab::DATABASE;
        $escaped = str_replace('_', '\\_', $db);
        $cases = [
            'global select' => ['audit_x1', "GRANT SELECT ON *.* TO 'audit_x1'@'%'", 'fuera de la base'],
            'write on another database' => ['audit_x2', 'GRANT INSERT ON `audit\\_lab\\_other`.* TO \'audit_x2\'@\'%\'', 'distintos de lectura'],
            'write on one table' => ['audit_x3', "GRANT UPDATE ON `{$db}`.`harvests` TO 'audit_x3'@'%'", 'distintos de lectura'],
            'grant option' => ['audit_x4', "GRANT SELECT ON `{$escaped}`.* TO 'audit_x4'@'%' WITH GRANT OPTION", 'conceder'],
        ];
        $admin->unprepared('DROP ROLE IF EXISTS audit_x_writer');
        try {
            foreach ($cases as $label => [$user, $grant]) {
                AuditLab::useAsAuditTarget($db, $user, AuditLab::createAccount($user, 'SELECT', $db));
                $admin->unprepared($grant);

                [$code, $output] = $this->audit([]);

                $this->assertSame(3, $code, $label);
                $this->assertStringContainsString($cases[$label][2], $output, $label);
            }
            $password = AuditLab::createAccount('audit_x5', 'SELECT', $db);
            $admin->unprepared('CREATE ROLE audit_x_writer');
            $admin->unprepared("GRANT INSERT, UPDATE, DELETE ON `{$escaped}`.* TO audit_x_writer");
            $admin->unprepared("GRANT audit_x_writer TO 'audit_x5'@'%'");
            $admin->unprepared("SET DEFAULT ROLE audit_x_writer FOR 'audit_x5'@'%'");
            AuditLab::useAsAuditTarget($db, 'audit_x5', $password);

            [$code] = $this->audit([]);

            $this->assertSame(3, $code, 'role');
        } finally {
            foreach (['audit_x1', 'audit_x2', 'audit_x3', 'audit_x4', 'audit_x5'] as $user) {
                $admin->unprepared("DROP USER IF EXISTS '{$user}'@'%'");
            }
            $admin->unprepared('DROP ROLE IF EXISTS audit_x_writer');
        }
    }

    public function test_the_read_only_account_reads_but_the_engine_rejects_every_write_outside_any_transaction(): void
    {
        $this->seedDataset(10);
        $before = $this->checksums();
        $db = DB::connection('inventory_audit');

        $this->assertGreaterThan(0, $db->table('harvests')->count());
        foreach ([
            'insert' => fn () => $db->table('harvests')->insert(['id' => 99999, 'harvest_start_date' => '2025-01-01']),
            'update' => fn () => $db->table('harvest_stocks')->update(['sold_qty' => 1]),
            'delete' => fn () => $db->table('invoices')->delete(),
            'truncate' => fn () => $db->unprepared('TRUNCATE TABLE invoice_items'),
            'ddl' => fn () => $db->unprepared('CREATE TABLE audit_intruder (id INT)'),
            'drop' => fn () => $db->unprepared('DROP TABLE containers'),
        ] as $label => $write) {
            try {
                $write();
                $this->fail("$label no fue rechazado");
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertContains((int) $e->errorInfo[1], [1142, 1044, 1143, 1370], $label);
            }
        }
        $this->assertSame($before, $this->checksums());
    }

    public function test_the_audit_reads_only_the_dedicated_database_and_never_the_main_one(): void
    {
        $this->setUpAuditScenario();
        $mainHarvest = $this->auditHarvest(777);
        $this->saleInvoice([[$mainHarvest, 100]]);
        $dataset = $this->seedDataset(12);
        $before = $this->checksums();
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();

        $report = $this->report(['--chunk' => 3]);

        $this->assertSame([], DB::connection()->getQueryLog(), 'la conexión principal no debe recibir consultas de negocio');
        $this->assertSame('isolated', $report['meta']['profile']);
        $this->assertSame($dataset->rows['harvests'] - $dataset->archetypes['no_sales'], $report['summary']['harvests_analyzed'], 'solo cosechas del destino aislado');
        $this->assertSame($before, $this->checksums(), 'las tablas del destino quedan idénticas');
        $csv = sys_get_temp_dir().DIRECTORY_SEPARATOR.'audit02a_'.bin2hex(random_bytes(4)).'.csv';
        $this->audit(['--format' => 'csv', '--output' => $csv]);
        $this->assertStringNotContainsString('777', (string) file_get_contents($csv));
        @unlink($csv);
    }
}
