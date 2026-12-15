<?php

namespace App\Services\InventoryAudit;

final class AuditReportFormatter
{
    private const CSV_COLUMNS = ['category', 'code', 'certainty', 'seller_id', 'harvest_id', 'invoice_id', 'container_id',
        'ledger_difference_kg', 'physical_difference_kg', 'reconstruction_unambiguous', 'movement_ids', 'reason', 'recommendation'];

    /** @param  array<string, mixed>  $report */
    public function toJson(array $report): string
    {
        return json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /** @param  array<string, mixed>  $report */
    public function toCsv(array $report): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, self::CSV_COLUMNS, ',', '"', '');
        foreach ($report['findings'] as $finding) {
            $row = [];
            foreach (self::CSV_COLUMNS as $column) {
                $value = $finding[$column] ?? '';
                $row[] = self::cell(is_array($value) ? implode(' ', $value) : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value));
            }
            fputcsv($stream, $row, ',', '"', '');
        }
        if (($report['meta']['completeness']['complete'] ?? true) === false) {
            fputcsv($stream, ['REPORT_INCOMPLETE', 'EXECUTION_LIMIT', '', '', '', '', '', '', '', '', '', $report['meta']['completeness']['notice'], ''], ',', '"', '');
        }
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** Neutralises spreadsheet formulas: a cell must never start with = + - @ tab or CR. */
    private static function cell(string $value): string
    {
        return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'".$value : $value;
    }
}
