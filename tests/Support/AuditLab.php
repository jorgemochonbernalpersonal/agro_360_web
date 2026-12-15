<?php

namespace Tests\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Disposable MariaDB used only by the isolated-audit tests (AUD-STOCK-02A).
 *
 * It refuses to touch anything that is not a loopback server and a database called audit_lab_*.
 * Credentials come from the environment (AUDIT_LAB_ADMIN_PASSWORD, AUDIT_LAB_PORT) and are never
 * stored in the repository; the accounts it creates get random passwords that live in memory only.
 */
final class AuditLab
{
    public const DATABASE = 'audit_lab_copy';

    public const OTHER = 'audit_lab_other';

    /** @var array<string, string> account => password, kept in memory only */
    private static array $passwords = [];

    public static function available(): bool
    {
        if (! is_string(env('AUDIT_LAB_ADMIN_PASSWORD')) || env('AUDIT_LAB_ADMIN_PASSWORD') === '') {
            return false;
        }
        try {
            self::admin()->selectOne('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public static function admin(): ConnectionInterface
    {
        config(['database.connections.audit_lab_admin' => self::config('root', (string) env('AUDIT_LAB_ADMIN_PASSWORD'), null)]);

        return DB::connection('audit_lab_admin');
    }

    public static function password(string $user): string
    {
        return self::$passwords[$user] ?? '';
    }

    /** Account that prepares synthetic data: a different user from the read-only auditor. */
    public static function seed(string $database = self::DATABASE): ConnectionInterface
    {
        self::assertLab($database);
        config(['database.connections.audit_lab_seed' => self::config(self::account('seed', $database), self::$passwords[self::account('seed', $database)] ?? '', $database)]);
        DB::purge('audit_lab_seed');

        return DB::connection('audit_lab_seed');
    }

    /** Creates the database, its tables (copied from the test schema without foreign keys) and both accounts. */
    public static function provision(string $database = self::DATABASE, bool $marker = true): void
    {
        self::assertLab($database);
        $admin = self::admin();
        $admin->unprepared("DROP DATABASE IF EXISTS `{$database}`");
        $admin->unprepared("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        self::createAccount(self::account('ro', $database), 'SELECT', $database);
        self::createAccount(self::account('seed', $database), 'ALL PRIVILEGES', $database);
        $seed = self::seed($database);
        foreach (['containers', 'harvests', 'invoices', 'invoice_items', 'harvest_stocks', 'container_histories', 'container_current_states'] as $table) {
            $ddl = DB::connection()->selectOne("SHOW CREATE TABLE `{$table}`")->{'Create Table'};
            $seed->unprepared(self::withoutForeignKeys($ddl));
        }
        if ($marker) {
            $seed->unprepared('CREATE TABLE audit_copy_marker (copy_id VARCHAR(64) NOT NULL, kind VARCHAR(32) NOT NULL, cutoff_at DATETIME NOT NULL)');
            $seed->table('audit_copy_marker')->insert(['copy_id' => 'synthetic-lab-1', 'kind' => 'audit_copy', 'cutoff_at' => '2026-12-15 00:00:00']);
        }
    }

    /** Extra account (for rejection tests) with the given privileges on the lab database; returns its random password. */
    public static function createAccount(string $user, string $privileges, string $database = self::DATABASE): string
    {
        self::assertLab($database);
        $password = self::$passwords[$user] = bin2hex(random_bytes(10));
        $admin = self::admin();
        $admin->unprepared("DROP USER IF EXISTS '{$user}'@'%'");
        $admin->unprepared("CREATE USER '{$user}'@'%' IDENTIFIED BY '{$password}'");
        $admin->unprepared("GRANT {$privileges} ON `".str_replace('_', '\\_', $database)."`.* TO '{$user}'@'%'");

        return $password;
    }

    /** Points the dedicated connection at the lab with the read-only account and authorises that target. */
    public static function useAsAuditTarget(string $database = self::DATABASE, ?string $user = null, ?string $password = null): void
    {
        self::assertLab($database);
        $user ??= self::account('ro', $database);
        $password ??= self::$passwords[$user] ?? '';
        $cfg = self::config($user, $password, $database);
        config([
            'database.connections.inventory_audit' => $cfg,
            'inventory_audit.enabled' => true,
            'inventory_audit.allowed_targets' => ["{$cfg['host']}:{$cfg['port']}/{$database}/{$user}"],
        ]);
        DB::purge('inventory_audit');
    }

    public static function drop(string $database = self::DATABASE): void
    {
        self::assertLab($database);
        self::admin()->unprepared("DROP DATABASE IF EXISTS `{$database}`");
        foreach (['ro', 'seed'] as $kind) {
            self::admin()->unprepared('DROP USER IF EXISTS \''.self::account($kind, $database).'\'@\'%\'');
        }
    }

    public static function account(string $kind, string $database): string
    {
        return 'audit_'.$kind.'_'.substr(md5($database), 0, 6);
    }

    private static function withoutForeignKeys(string $ddl): string
    {
        $lines = array_values(array_filter(explode("\n", $ddl), fn ($line) => ! preg_match('/^\s*CONSTRAINT `[^`]+` FOREIGN KEY/', $line)));
        foreach ($lines as $i => $line) {
            if (str_starts_with($line, ')') && $i > 0) {
                $lines[$i - 1] = rtrim($lines[$i - 1], ',');
            }
        }

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    private static function config(string $user, string $password, ?string $database): array
    {
        return ['driver' => 'mariadb', 'host' => '127.0.0.1', 'port' => (string) env('AUDIT_LAB_PORT', '3309'), 'database' => $database,
            'username' => $user, 'password' => $password, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
    }

    private static function assertLab(string $database): void
    {
        if (! str_starts_with($database, 'audit_lab_') || ! in_array((string) env('AUDIT_LAB_HOST', '127.0.0.1'), ['127.0.0.1', 'localhost'], true)) {
            throw new RuntimeException('AuditLab solo opera sobre bases audit_lab_* de un servidor local desechable.');
        }
    }
}
