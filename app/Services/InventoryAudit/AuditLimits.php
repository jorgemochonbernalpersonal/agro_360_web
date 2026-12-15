<?php

namespace App\Services\InventoryAudit;

/** Operational limits. Reaching one never hides it: the report is flagged as incomplete. */
final readonly class AuditLimits
{
    public function __construct(public ?int $maxHarvests = null, public ?int $maxSeconds = null) {}

    public function harvestsLeft(int $processed): ?int
    {
        return $this->maxHarvests === null ? null : max(0, $this->maxHarvests - $processed);
    }

    /**
     * Cooperative guard: the report is serialised after the audit and that needs several times the memory of the
     * audit itself (several times for JSON, measured), so the audit stops once it has added a twentieth of PHP's memory_limit on top of what the process already used.
     */
    public function memoryNearLimit(int $usageAtStart = 0, ?int $limitBytes = null): bool
    {
        $limit = $limitBytes ?? self::iniBytes((string) ini_get('memory_limit'));

        return $limit > 0 && memory_get_usage(true) - $usageAtStart >= $limit * 0.05;
    }

    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    public function timeExceeded(float $startedAt): bool
    {
        return $this->maxSeconds !== null && (microtime(true) - $startedAt) >= $this->maxSeconds;
    }
}
