<?php

namespace App\Services;

use App\Exceptions\DocumentNumberException;
use App\Models\DocumentSeries;
use App\Models\Invoice;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use PDOException;

class DocumentNumberAllocator
{
    use DetectsConcurrencyErrors;

    public function next(int $userId, string $series, int $year): string
    {
        if (DB::transactionLevel() < 1) {
            throw DocumentNumberException::noTransaction();
        }

        try {
            $row = $this->lockedSeries($userId, $series, $year);

            $number = $this->format($series, $year, $row->last_number + 1);
            $this->assertFree($userId, $number);

            $row->update(['last_number' => $row->last_number + 1]);

            return $number;
        } catch (PDOException $e) {
            if ($this->causedByConcurrencyError($e)) {
                throw DocumentNumberException::busy($e);
            }

            throw $e;
        }
    }

    public function format(string $series, int $year, int $sequence): string
    {
        return sprintf('%s%d-%04d', $series, $year, $sequence);
    }

    public function highestIssued(int $userId, string $series, int $year): int
    {
        $prefix = $series.$year.'-';

        return (int) Invoice::withoutGlobalScopes()
            ->where('user_id', $userId)
            ->where('invoice_number', 'like', $this->escapeLike($prefix).'%')
            ->whereRaw('invoice_number regexp ?', ['^'.preg_quote($prefix, '/').'[0-9]+$'])
            ->selectRaw('max(cast(substring(invoice_number, ?) as unsigned)) as highest', [strlen($prefix) + 1])
            ->value('highest');
    }

    private function lockedSeries(int $userId, string $series, int $year): DocumentSeries
    {
        $key = ['user_id' => $userId, 'series' => $series, 'year' => $year];
        if (! DocumentSeries::where($key)->exists()) {
            DB::table('document_series')->insertOrIgnore($key + [
                'last_number' => $this->highestIssued($userId, $series, $year),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return DocumentSeries::where($key)->lockForUpdate()->firstOrFail();
    }

    private function assertFree(int $userId, string $number): void
    {
        $taken = Invoice::withoutGlobalScopes()
            ->where('user_id', $userId)
            ->where('invoice_number', $number)
            ->exists();

        if ($taken) {
            throw DocumentNumberException::conflict($number);
        }
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
