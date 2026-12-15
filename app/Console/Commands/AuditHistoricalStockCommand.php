<?php

namespace App\Console\Commands;

use App\Services\InventoryAudit\AuditEnvironmentGuard;
use App\Services\InventoryAudit\AuditReportFormatter;
use App\Services\InventoryAudit\AuditScope;
use App\Services\InventoryAudit\HistoricalStockAuditor;
use App\Services\InventoryAudit\InvalidAuditScope;
use App\Services\InventoryAudit\SafeReportFile;
use App\Services\InventoryAudit\UnauthorizedAuditEnvironment;
use Illuminate\Console\Command;
use Throwable;

/**
 * AUD-STOCK-01. Read-only: it has no repair, fix or apply option by design.
 *
 * Exit codes: 0 audit completed (with or without findings), 1 technical error,
 * 2 invalid arguments, 3 environment not authorised, 10 findings detected (only with --fail-on-findings).
 */
class AuditHistoricalStockCommand extends Command
{
    public const EXIT_ERROR = 1;

    public const EXIT_INVALID = 2;

    public const EXIT_UNAUTHORISED = 3;

    public const EXIT_FINDINGS = 10;

    protected $signature = 'inventory:audit-historical-stock
        {--seller= : Id del titular (usuario emisor de las facturas)}
        {--winery= : Id de la bodega propietaria de las cosechas}
        {--harvest= : Id de la cosecha}
        {--invoice= : Id de la factura}
        {--from= : Fecha inicial de factura (AAAA-MM-DD)}
        {--to= : Fecha final de factura (AAAA-MM-DD)}
        {--category=* : Categoría de hallazgo a mostrar (repetible)}
        {--format=console : console, json o csv}
        {--output= : Ruta del archivo json/csv (no debe existir, fuera de public/)}
        {--chunk=100 : Cosechas por lote (1-500)}
        {--fail-on-findings : Devuelve el código 10 si hay hallazgos distintos de operación legítima}';

    protected $description = 'Auditoría histórica de solo lectura de existencias: detecta el doble descuento de la entrega de ventas de cosecha (AUD-STOCK-01)';

    public function handle(AuditEnvironmentGuard $guard, HistoricalStockAuditor $auditor, AuditReportFormatter $formatter): int
    {
        try {
            $guard->assertAuthorised();
            $scope = AuditScope::fromOptions($this->options());
            $format = $this->format();
            $chunk = $this->chunk();
            if ($format === 'csv' && ! $this->option('output')) {
                throw new InvalidAuditScope('--format=csv requiere --output.');
            }
            $report = $auditor->audit($scope, $chunk);
            $this->emit($report, $format, $formatter);
        } catch (UnauthorizedAuditEnvironment $e) {
            $this->error($e->getMessage());

            return self::EXIT_UNAUTHORISED;
        } catch (InvalidAuditScope $e) {
            $this->error($e->getMessage());

            return self::EXIT_INVALID;
        } catch (Throwable $e) {
            $this->error('Error técnico durante la auditoría: '.get_class($e));

            return self::EXIT_ERROR;
        }

        return $this->option('fail-on-findings') && $report['summary']['harvests_with_findings'] > 0 ? self::EXIT_FINDINGS : self::SUCCESS;
    }

    private function format(): string
    {
        $format = (string) $this->option('format');
        if (! in_array($format, ['console', 'json', 'csv'], true)) {
            throw new InvalidAuditScope('--format debe ser console, json o csv.');
        }

        return $format;
    }

    private function chunk(): int
    {
        $chunk = (string) $this->option('chunk');
        if (! ctype_digit($chunk) || (int) $chunk < 1 || (int) $chunk > 500) {
            throw new InvalidAuditScope('--chunk debe estar entre 1 y 500.');
        }

        return (int) $chunk;
    }

    /** @param array<string, mixed> $report */
    private function emit(array $report, string $format, AuditReportFormatter $formatter): void
    {
        $output = $this->option('output');
        if ($format === 'console') {
            $output === null ? $this->renderConsole($report) : throw new InvalidAuditScope('--output requiere --format=json o csv.');

            return;
        }
        $contents = $format === 'json' ? $formatter->toJson($report) : $formatter->toCsv($report);
        if ($output === null) {
            $this->line($contents);

            return;
        }
        SafeReportFile::write((string) $output, $contents, $format);
        $this->info('Informe escrito en '.basename((string) $output));
    }

    /** @param array<string, mixed> $report */
    private function renderConsole(array $report): void
    {
        $summary = $report['summary'];
        $this->info('AUD-STOCK-01 · auditoría histórica de existencias (solo lectura)');
        $this->line('Entorno: '.$report['meta']['environment'].' · Ejecutada: '.$report['meta']['executed_at']);
        $this->line('Cosechas: '.$summary['harvests_analyzed'].' · Facturas: '.$summary['invoices_analyzed'].' · Movimientos: '.$summary['movements_analyzed']);
        $this->table(['Categoría', 'Hallazgos', 'Cosechas'], array_map(
            fn (string $c, int $n) => [$c, $n, $summary['harvests_by_category'][$c]],
            array_keys($summary['findings_by_category']),
            $summary['findings_by_category'],
        ));
        $this->line('Confirmado (kg): ledger '.$summary['confirmed_quantities_kg']['ledger'].' · físico '.$summary['confirmed_quantities_kg']['physical']);
        $this->line('Estimado (kg, NO confirmado): ledger '.$summary['estimated_quantities_kg']['ledger'].' · físico '.$summary['estimated_quantities_kg']['physical']);
        foreach ($report['findings'] as $f) {
            if ($f['category'] === 'LEGITIMATE_OPERATION') {
                continue;
            }
            $this->newLine();
            $this->line("[{$f['category']}/{$f['code']}] ({$f['certainty']}) cosecha ".($f['harvest_id'] ?? '-').' factura '.($f['invoice_id'] ?? '-').($f['container_id'] ? " contenedor {$f['container_id']}" : ''));
            $this->line('  '.$f['reason']);
            $this->line('  Recomendación: '.$f['recommendation']);
        }
        $this->newLine();
        foreach ($summary['limitations'] as $limitation) {
            $this->line('· '.$limitation);
        }
    }
}
