<?php

namespace App\Services\InventoryAudit;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Guard of the "isolated" profile (dedicated connection to a frozen copy of the data).
 *
 * What the application can prove: the profile is enabled, the target is on an explicit list, it is
 * not the application's own database or account, the host is local, the connection really lands on
 * that database, the copy carries a marker table, and the account can only SELECT on that database.
 * What it cannot prove: that the copy contains no production data, that it is frozen, or that the
 * server is disposable. Those depend on the operating procedure (see the AUD-STOCK-02B document).
 * Nothing here queries a business table; there is no option that skips a check.
 */
final class IsolatedAuditGuard
{
    private const LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    public function assertAuthorised(): void
    {
        $this->assertConfiguration();
        $db = DB::connection(AuditConnection::ISOLATED);
        $this->assertTargetIsReached($db);
        $this->assertMarker($db);
        $this->assertGrants($db);
    }

    private function assertConfiguration(): void
    {
        if (app()->environment('production') || config('inventory_audit.enabled') !== true) {
            throw new UnauthorizedAuditEnvironment('El perfil de auditoría aislada está deshabilitado en este entorno.');
        }
        $cfg = config('database.connections.'.AuditConnection::ISOLATED);
        foreach (['host', 'port', 'database', 'username'] as $key) {
            if (! is_array($cfg) || ! is_string($cfg[$key] ?? null) && ! is_int($cfg[$key] ?? null) || (string) $cfg[$key] === '') {
                throw new UnauthorizedAuditEnvironment('La conexión de auditoría dedicada no está configurada.');
            }
        }
        if (! in_array($cfg['host'], self::LOCAL_HOSTS, true)) {
            throw new UnauthorizedAuditEnvironment('Esta versión solo admite destinos locales o desechables.');
        }
        $target = "{$cfg['host']}:{$cfg['port']}/{$cfg['database']}/{$cfg['username']}";
        if (! in_array($target, (array) config('inventory_audit.allowed_targets'), true)) {
            throw new UnauthorizedAuditEnvironment('El destino de auditoría no figura en la lista de destinos autorizados.');
        }
        $main = config('database.connections.'.config('database.default'));
        $sameServer = (string) ($main['host'] ?? '') === (string) $cfg['host'] && (string) ($main['port'] ?? '') === (string) $cfg['port'];
        if (($sameServer && (string) ($main['database'] ?? '') === (string) $cfg['database']) || (string) ($main['username'] ?? '') === (string) $cfg['username']) {
            throw new UnauthorizedAuditEnvironment('La conexión de auditoría coincide con la conexión principal de la aplicación.');
        }
    }

    private function assertTargetIsReached(ConnectionInterface $db): void
    {
        try {
            $row = $db->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account');
        } catch (Throwable) {
            throw new UnauthorizedAuditEnvironment('No se pudo abrir la conexión de auditoría dedicada.');
        }
        $cfg = config('database.connections.'.AuditConnection::ISOLATED);
        if (($row->db ?? null) !== $cfg['database'] || ! str_starts_with((string) ($row->account ?? ''), $cfg['username'].'@')) {
            throw new UnauthorizedAuditEnvironment('La conexión de auditoría no llega a la base de datos autorizada.');
        }
    }

    private function assertMarker(ConnectionInterface $db): void
    {
        try {
            $marker = $db->table('audit_copy_marker')->where('kind', 'audit_copy')->first();
        } catch (Throwable) {
            $marker = null;
        }
        if ($marker === null || trim((string) ($marker->copy_id ?? '')) === '' || empty($marker->cutoff_at)) {
            throw new UnauthorizedAuditEnvironment('La base de datos no declara ser una copia de auditoría (falta la marca audit_copy_marker).');
        }
    }

    private function assertGrants(ConnectionInterface $db): void
    {
        try {
            $grants = array_map(fn ($row) => (string) array_values((array) $row)[0], $db->select('SHOW GRANTS FOR CURRENT_USER()'));
        } catch (Throwable) {
            throw new UnauthorizedAuditEnvironment('No se pudieron inspeccionar los permisos de la cuenta de auditor�a.');
        }
        ReadOnlyGrants::assertOnlyReads($grants, (string) config('database.connections.'.AuditConnection::ISOLATED.'.database'));
    }
}
