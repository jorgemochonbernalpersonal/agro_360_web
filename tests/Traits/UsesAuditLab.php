<?php

namespace Tests\Traits;

use App\Services\InventoryAudit\AuditConnection;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\AuditLab;
use Tests\Support\SyntheticAuditDataset;

/** Disposable-MariaDB plumbing shared by the isolated-audit tests (AUD-STOCK-02A). */
trait UsesAuditLab
{
    private const COMMAND = 'inventory:audit-historical-stock';

    private const BUSINESS = ['harvest_stocks', 'container_histories', 'container_current_states', 'containers', 'invoices', 'invoice_items', 'harvests'];

    protected function setUpAuditLab(): void
    {
        if (! AuditLab::available()) {
            $this->markTestSkipped('Requiere el MariaDB desechable de pruebas (AUDIT_LAB_ADMIN_PASSWORD).');
        }
        AuditLab::provision();
        AuditLab::useAsAuditTarget();
    }

    protected function tearDownAuditLab(): void
    {
        if (AuditLab::available()) {
            AuditLab::drop();
            AuditLab::drop(AuditLab::OTHER);
        }
        app(AuditConnection::class)->reset();
    }

    /** @return array{0: int, 1: string} */
    private function audit(array $options): array
    {
        $code = Artisan::call(self::COMMAND, $options + ['--profile' => 'isolated', '--winery' => 500, '--format' => 'json']);

        return [$code, Artisan::output()];
    }

    /** @return array<string, mixed> */
    private function report(array $options = []): array
    {
        [$code, $output] = $this->audit($options);
        $this->assertContains($code, [0, 11], $output);

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    private function seedDataset(int $harvests = 40, int $seed = 7): SyntheticAuditDataset
    {
        $dataset = new SyntheticAuditDataset(AuditLab::seed(), $seed);
        $dataset->generate($harvests);

        return $dataset;
    }

    /** @return array<string, string> */
    private function checksums(): array
    {
        $result = [];
        foreach (self::BUSINESS as $table) {
            $result[$table] = (string) array_values((array) AuditLab::admin()->selectOne('CHECKSUM TABLE `'.AuditLab::DATABASE."`.`{$table}`"))[1];
        }

        return $result;
    }
}
