<?php

namespace Tests\Unit\Services\InventoryAudit;

use App\Services\InventoryAudit\AuditLimits;
use PHPUnit\Framework\TestCase;

class AuditLimitsTest extends TestCase
{
    public function test_memory_limit_values_are_read_like_php_does(): void
    {
        $this->assertSame(-1, AuditLimits::iniBytes('-1'));
        $this->assertSame(-1, AuditLimits::iniBytes(''));
        $this->assertSame(134217728, AuditLimits::iniBytes('128M'));
        $this->assertSame(2147483648, AuditLimits::iniBytes('2G'));
        $this->assertSame(262144, AuditLimits::iniBytes('256k'));
        $this->assertSame(1000, AuditLimits::iniBytes('1000'));
    }

    public function test_the_memory_guard_trips_only_with_a_real_limit_and_enough_growth(): void
    {
        $limits = new AuditLimits;

        $this->assertFalse($limits->memoryNearLimit(0, -1), 'sin límite no se detiene');
        $this->assertTrue($limits->memoryNearLimit(0, 1024), 'con un límite diminuto el uso actual ya lo supera');
        $this->assertFalse($limits->memoryNearLimit(memory_get_usage(true), 1073741824), 'el crecimiento desde el inicio es pequeño');
    }

    public function test_time_and_harvest_limits_are_cooperative_checks(): void
    {
        $limits = new AuditLimits(maxHarvests: 10, maxSeconds: 5);

        $this->assertSame(3, $limits->harvestsLeft(7));
        $this->assertSame(0, $limits->harvestsLeft(12));
        $this->assertFalse($limits->timeExceeded(microtime(true)));
        $this->assertTrue($limits->timeExceeded(microtime(true) - 6));
        $this->assertNull((new AuditLimits)->harvestsLeft(3));
    }
}
