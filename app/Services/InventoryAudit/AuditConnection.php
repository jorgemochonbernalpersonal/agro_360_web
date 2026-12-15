<?php

namespace App\Services\InventoryAudit;

use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only door through which the audit reaches the database. It never touches the
 * application's default connection unless the "testing" profile is in force, and
 * it never falls back to it when the isolated profile was requested.
 */
#[Singleton]
final class AuditConnection
{
    public const ISOLATED = 'inventory_audit';

    private ?string $isolated = null;

    public function useIsolated(): void
    {
        $this->isolated = self::ISOLATED;
    }

    public function reset(): void
    {
        $this->isolated = null;
    }

    public function isIsolated(): bool
    {
        return $this->isolated !== null;
    }

    public function db(): ConnectionInterface
    {
        return DB::connection($this->isolated);
    }
}
