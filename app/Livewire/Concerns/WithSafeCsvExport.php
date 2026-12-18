<?php

namespace App\Livewire\Concerns;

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
}
