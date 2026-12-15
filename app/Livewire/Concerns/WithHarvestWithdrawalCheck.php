<?php

namespace App\Livewire\Concerns;

use App\Models\Plot;
use App\Services\Validators\HarvestWithdrawalEvaluator;
use App\Services\Validators\WithdrawalPeriodValidator;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/**
 * Plazos de seguridad de los formularios de cosecha, evaluados en las fechas de la cosecha.
 */
trait WithHarvestWithdrawalCheck
{
    public bool $hasActiveWithdrawal = false;

    public array $activeWithdrawalTreatments = [];

    public bool $withdrawalAcknowledged = false;

    public string $withdrawalReason = '';

    public function updatedActivityDate(): void
    {
        $this->checkWithdrawalPeriods();
    }

    public function updatedHarvestStartDate(): void
    {
        $this->checkWithdrawalPeriods();
    }

    public function updatedHarvestEndDate(): void
    {
        $this->checkWithdrawalPeriods();
    }

    /**
     * The acknowledgement only covers the warning it was given for: any change drops it.
     */
    protected function checkWithdrawalPeriods(): void
    {
        $plot = is_numeric($this->plot_id) ? Plot::find($this->plot_id) : null;
        $window = $this->harvestWindow();
        $entries = $plot && $window ? $this->withdrawalEntries($plot, ...$window) : [];

        if ($this->warningIdentity($entries) !== $this->warningIdentity($this->activeWithdrawalTreatments)) {
            $this->withdrawalAcknowledged = false;
            $this->withdrawalReason = '';
        }

        $this->hasActiveWithdrawal = $entries !== [];
        $this->activeWithdrawalTreatments = $entries;
    }

    protected function resetWithdrawalWarning(): void
    {
        $this->hasActiveWithdrawal = false;
        $this->activeWithdrawalTreatments = [];
        $this->withdrawalAcknowledged = false;
        $this->withdrawalReason = '';
    }

    protected function buildWithdrawalNotes(): string
    {
        $notes = (string) $this->notes;

        if (! $this->hasActiveWithdrawal || ! $this->withdrawalAcknowledged) {
            return $notes;
        }

        $warningNote = "\n\n⚠️ COSECHA CON PLAZO DE SEGURIDAD ACTIVO\n";
        $warningNote .= 'Motivo: '.$this->withdrawalReason."\n";
        $warningNote .= "Tratamientos activos:\n";
        foreach ($this->activeWithdrawalTreatments as $treatment) {
            $warningNote .= "- {$treatment['product_name']} (aplicado el {$treatment['application_date']}, seguro desde {$treatment['safe_date']})\n";
        }

        if (str_contains($notes, trim($warningNote))) {
            return $notes;
        }

        return $warningNote.($notes ? "\n".$notes : '');
    }

    /** The remaining days move with the clock, so they do not identify a warning. */
    private function warningIdentity(array $entries): array
    {
        return array_map(fn (mixed $entry) => Arr::except((array) $entry, 'days_remaining'), $entries);
    }

    /**
     * The real picking: start..end. The registration date (activity_date) never extends it.
     *
     * @return array{Carbon, Carbon|null}|null
     */
    private function harvestWindow(): ?array
    {
        $start = $this->parseHarvestDate($this->harvest_start_date);

        return $start ? [$start, $this->parseHarvestDate($this->harvest_end_date)] : null;
    }

    private function parseHarvestDate(mixed $value): ?Carbon
    {
        return is_string($value) && Carbon::hasFormat($value, 'Y-m-d')
            ? Carbon::createFromFormat('!Y-m-d', $value)
            : null;
    }

    /**
     * Own treatments are listed one by one. Treatments of another account collapse into a
     * neutral notice, shown only to the current owner of the plot.
     */
    private function withdrawalEntries(Plot $plot, Carbon $from, ?Carbon $to): array
    {
        $evaluation = (new HarvestWithdrawalEvaluator)->evaluate($plot->id, $from, $to);
        $active = collect($evaluation['rows'])
            ->filter(fn (array $row) => $row['state'] !== HarvestWithdrawalEvaluator::ROW_CLEAR);
        [$own, $others] = $active->partition(fn (array $row) => $row['activity']->viticulturist_id === Auth::id());

        $entries = $own->map(function (array $row) {
            $activity = $row['activity'];
            $treatment = $activity->phytosanitaryTreatment;

            return $this->withdrawalEntry(
                $row['safe_date']
                    ? $treatment->productLabelFor(Auth::id())
                    : WithdrawalPeriodValidator::unverifiableNotice(true),
                $row['safe_date'],
                $activity->activity_date->format('d/m/Y'),
                $row['safe_date'] ? (int) $treatment->product->withdrawal_period_days : null
            );
        })->values()->all();

        if ($plot->viticulturist_id !== Auth::id()) {
            return $entries;
        }

        if ($others->contains(fn (array $row) => $row['safe_date'] !== null)) {
            $latest = $active->pluck('safe_date')->filter()->max();
            $entries[] = $this->withdrawalEntry(WithdrawalPeriodValidator::previousRestrictionNotice($latest), $latest);
        }

        if ($others->contains(fn (array $row) => $row['safe_date'] === null)) {
            $entries[] = $this->withdrawalEntry(WithdrawalPeriodValidator::unverifiableNotice(false), null);
        }

        return $entries;
    }

    private function withdrawalEntry(string $label, ?CarbonInterface $safeDate, string $applicationDate = '—', ?int $days = null): array
    {
        return [
            'product_name' => $label,
            'application_date' => $applicationDate,
            'withdrawal_days' => $days ?? '—',
            'safe_date' => $safeDate?->format('d/m/Y') ?? '—',
            'days_remaining' => $safeDate ? now()->diffInDays($safeDate, false) : null,
        ];
    }
}
