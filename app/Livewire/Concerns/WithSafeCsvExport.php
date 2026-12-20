<?php

namespace App\Livewire\Concerns;

use App\Services\SecurityLogger;
use Illuminate\Support\Facades\Auth;

trait WithSafeCsvExport
{
    /**
     * @param array<int, mixed> $values
     *
     * @return array<int, mixed>
     */
    protected function csvSafeRow(array $values): array
    {
        return array_map(fn (mixed $value) => $this->csvSafe($value), $values);
    }

    protected function csvSafe(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return preg_match('/^[\s\p{Cf}\p{Cc}]*[=+\-@]|^[\t\r]/u', $value) === 1 ? "'".$value : $value;
    }

    /**
     * @param array<string, mixed> $filters
     */
    protected function auditCsvExport(string $type, int $count, array $filters = []): void
    {
        $active = array_keys(array_filter(
            $filters,
            fn (mixed $value) => $value !== null && $value !== '' && $value !== 'all' && $value !== false
        ));

        SecurityLogger::logSecurityEvent('admin_csv_exported', [
            'admin_id' => Auth::id(),
            'export_type' => $type,
            'record_count' => $count,
            'filters' => $active,
        ]);
    }
}
