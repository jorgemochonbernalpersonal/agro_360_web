<?php

namespace Tests\Feature\Commands;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\Support\AuditLab;
use Tests\TestCase;
use Tests\Traits\UsesAuditLab;

/**
 * AUD-STOCK-02A · the whole artisan process (boot, providers, cache, session, queue, logging) against a decoy main database.
 * The decoy's account is fully privileged on purpose: any access to it is recorded by the lab server's general log.
 */
class HistoricalStockAuditProcessTest extends TestCase
{
    use RefreshDatabase;
    use UsesAuditLab;

    private const DECOY = 'audit_lab_decoy';

    private const SIDE_TABLES = ['cache', 'cache_locks', 'sessions', 'jobs', 'failed_jobs'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuditLab();
    }

    protected function tearDown(): void
    {
        if (AuditLab::available()) {
            AuditLab::admin()->unprepared('SET GLOBAL general_log = 0');
            AuditLab::drop(self::DECOY);
        }
        $this->tearDownAuditLab();
        parent::tearDown();
    }

    public function test_the_whole_process_never_touches_the_main_connection_nor_writes_anything_indirectly(): void
    {
        $this->seedDataset(15);
        AuditLab::provision(self::DECOY);
        $decoy = AuditLab::seed(self::DECOY);
        foreach (self::SIDE_TABLES as $table) {
            $ddl = DB::connection()->selectOne("SHOW CREATE TABLE `{$table}`")->{'Create Table'};
            $decoy->unprepared($ddl);
        }
        $decoy->table('cache')->insert(['key' => 'sentinel', 'value' => 'x', 'expiration' => 2000000000]);
        $before = $this->decoyChecksums();
        $admin = AuditLab::admin();
        $admin->unprepared("SET GLOBAL log_output = 'TABLE'");
        $restartLog = function () use ($admin): void {
            $admin->unprepared('SET GLOBAL general_log = 0');
            $admin->unprepared('TRUNCATE TABLE mysql.general_log');
            $admin->unprepared('SET GLOBAL general_log = 1');
        };
        $decoyUser = AuditLab::account('seed', self::DECOY);
        $restartLog();
        $decoy->select('SELECT 1');
        $this->assertNotEmpty($admin->select('SELECT 1 FROM mysql.general_log WHERE user_host LIKE ? LIMIT 1', ["%{$decoyUser}%"]), 'El registro del servidor no ve la cuenta se�uelo');
        $restartLog();

        $process = new Process([PHP_BINARY, 'artisan', 'inventory:audit-historical-stock', '--profile=isolated', '--winery=500', '--format=json'], base_path(), $this->environment());
        $process->setTimeout(60);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $this->fail('El proceso no termin�: '.$process->getErrorOutput().substr($process->getOutput(), 0, 2000));
        }
        $admin->unprepared('SET GLOBAL general_log = 0');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('isolated', $report['meta']['profile']);
        $this->assertTrue($report['meta']['completeness']['complete']);
        $this->assertSame($before, $this->decoyChecksums(), 'La base principal señuelo cambió');

        $statements = $admin->select('SELECT command_type, CAST(argument AS CHAR) AS argument FROM mysql.general_log WHERE user_host LIKE ?', ["%{$decoyUser}%"]);
        $this->assertSame([], $statements, 'La conexión principal se usó: '.json_encode($statements));
        $auditUser = AuditLab::account('ro', AuditLab::DATABASE);
        $writes = $admin->select("SELECT CAST(argument AS CHAR) AS argument FROM mysql.general_log WHERE user_host LIKE ? AND command_type = 'Query' AND argument REGEXP '^(insert|update|delete|replace|create|alter|drop|truncate|grant)'", ["%{$auditUser}%"]);
        $this->assertSame([], $writes);
        $this->assertGreaterThan(0, count($admin->select('SELECT 1 FROM mysql.general_log WHERE user_host LIKE ? LIMIT 1', ["%{$auditUser}%"])));
    }

    public function test_running_out_of_memory_is_declared_as_an_incomplete_report_never_as_a_clean_one(): void
    {
        $this->seedDataset(6000, 11);

        $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', 'artisan', 'inventory:audit-historical-stock', '--profile=isolated', '--winery=500', '--format=json', '--chunk=50'], base_path(), $this->environment());
        $process->setTimeout(120)->run();

        $this->assertSame(11, $process->getExitCode(), $process->getErrorOutput());
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['meta']['completeness']['complete']);
        $this->assertSame('memory', $report['meta']['completeness']['stopped_by']);
        $this->assertGreaterThan(0, $report['meta']['completeness']['harvests_pending']);
        $this->assertGreaterThan(0, $report['meta']['completeness']['harvests_processed']);
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        $port = (string) env('AUDIT_LAB_PORT', '3309');
        $decoyUser = AuditLab::account('seed', self::DECOY);
        $ro = AuditLab::account('ro', AuditLab::DATABASE);
        $cfg = config('database.connections.inventory_audit');

        return [
            'APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'DB_CONNECTION' => 'mariadb', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => $port, 'DB_DATABASE' => self::DECOY,
            'DB_USERNAME' => $decoyUser, 'DB_PASSWORD' => AuditLab::password($decoyUser),
            'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'database', 'QUEUE_CONNECTION' => 'database', 'LOG_CHANNEL' => 'stderr',
            'INVENTORY_AUDIT_ENABLED' => 'true', 'INVENTORY_AUDIT_DB_HOST' => '127.0.0.1', 'INVENTORY_AUDIT_DB_PORT' => $port,
            'INVENTORY_AUDIT_DB_DATABASE' => AuditLab::DATABASE, 'INVENTORY_AUDIT_DB_USERNAME' => $ro, 'INVENTORY_AUDIT_DB_PASSWORD' => (string) $cfg['password'],
            'INVENTORY_AUDIT_ALLOWED_TARGETS' => "127.0.0.1:{$port}/".AuditLab::DATABASE."/{$ro}",
        ];
    }

    /** @return array<string, string> */
    private function decoyChecksums(): array
    {
        $result = [];
        foreach ([...self::BUSINESS, ...self::SIDE_TABLES] as $table) {
            $result[$table] = (string) array_values((array) AuditLab::admin()->selectOne('CHECKSUM TABLE `'.self::DECOY."`.`{$table}`"))[1];
        }

        return $result;
    }
}
