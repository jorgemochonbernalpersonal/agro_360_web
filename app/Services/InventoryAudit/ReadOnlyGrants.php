<?php

namespace App\Services\InventoryAudit;

/**
 * Decides, from the text of SHOW GRANTS, whether an account can only read one database.
 * Fails closed: anything it cannot classify (roles, proxies, unknown privileges) is rejected.
 * Grant lines are never echoed in messages because they can carry password hashes.
 */
final class ReadOnlyGrants
{
    /** @param list<string> $grants */
    public static function assertOnlyReads(array $grants, string $database): void
    {
        $canRead = false;
        foreach ($grants as $line) {
            if (! preg_match('/^GRANT\s+(.+?)\s+ON\s+(.+?)\s+TO\s/is', $line, $m)) {
                throw new UnauthorizedAuditEnvironment('La cuenta de auditoría tiene un permiso o rol que no puede verificarse como solo lectura.');
            }
            if (preg_match('/\bGRANT\s+OPTION\b/i', (string) preg_replace('/^GRANT\s+.+?\s+ON\s+.+?\s+TO\s/is', '', $line))) {
                throw new UnauthorizedAuditEnvironment('La cuenta de auditoría puede conceder permisos.');
            }
            $privileges = array_map('trim', explode(',', strtoupper((string) preg_replace('/\([^)]*\)/', '', $m[1]))));
            foreach ($privileges as $privilege) {
                if (! in_array($privilege, ['SELECT', 'USAGE'], true)) {
                    throw new UnauthorizedAuditEnvironment('La cuenta de auditoría tiene permisos distintos de lectura.');
                }
            }
            if (in_array('SELECT', $privileges, true)) {
                if (! self::targetsOnly($m[2], $database)) {
                    throw new UnauthorizedAuditEnvironment('La cuenta de auditoría lee fuera de la base de datos autorizada.');
                }
                $canRead = true;
            }
        }
        if (! $canRead) {
            throw new UnauthorizedAuditEnvironment('La cuenta de auditoría no tiene permiso de lectura sobre la base autorizada.');
        }
    }

    /**
     * In GRANT, an unescaped "_" in a database name is a wildcard and would also cover other databases,
     * so only the escaped form (audit\_lab\_copy) is accepted as "this database and no other".
     */
    private static function targetsOnly(string $object, string $database): bool
    {
        $escaped = str_replace('_', '\\_', $database);

        return (bool) preg_match('/^`'.preg_quote($escaped, '/').'`\.(\*|`[^`]+`)$/', trim($object));
    }
}
