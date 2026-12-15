<?php

namespace App\Services\InventoryAudit;

use Illuminate\Support\Facades\DB;

/**
 * AUD-STOCK-01 is only authorised on the synthetic test database.
 * Enabling it for real data needs a separate authorisation and a code change
 * reviewed on its own: there is deliberately no option or environment variable
 * that widens this list.
 */
final class AuditEnvironmentGuard
{
    private const ALLOWED_ENVIRONMENTS = ['testing'];

    private const ALLOWED_DATABASES = ['agro365_test'];

    public function assertAuthorised(): void
    {
        $environment = app()->environment();
        $database = (string) DB::connection()->getDatabaseName();

        if (! in_array($environment, self::ALLOWED_ENVIRONMENTS, true) || ! in_array($database, self::ALLOWED_DATABASES, true)) {
            throw new UnauthorizedAuditEnvironment(
                'La auditoría histórica de existencias solo está autorizada sobre datos sintéticos de pruebas '
                .'(entorno "testing" y base de datos de pruebas). Entorno actual: "'.$environment.'".'
            );
        }
    }
}
