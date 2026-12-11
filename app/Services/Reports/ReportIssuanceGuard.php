<?php

namespace App\Services\Reports;

use App\Exceptions\ReportIssuanceBlockedException;
use App\Models\AgriculturalActivity;
use App\Services\Validators\PacComplianceValidator;
use Illuminate\Support\Collection;

/**
 * Decides, from the very data about to be printed, whether a new official report may be issued.
 */
class ReportIssuanceGuard
{
    private const LISTED_ACTIVITIES = 5;

    public function __construct(private PacComplianceValidator $pacValidator) {}

    /** @param Collection<int, AgriculturalActivity> $activities */
    public function assertPhytosanitaryReport(Collection $activities): void
    {
        if ($activities->isEmpty()) {
            throw new ReportIssuanceBlockedException(__('No hay tratamientos fitosanitarios registrados en el periodo seleccionado.'));
        }

        $this->assertPlotsAvailable($activities);
        $this->assertTreatmentData($activities);

        // PAC messages describe the product, so they are only read once every product is known to be visible.
        $errors = collect($this->pacValidator->validateActivities($activities)['errors'])
            ->pluck('errors', 'activity_id');

        $this->block($activities, fn (AgriculturalActivity $activity) => $errors->get($activity->id, []));
    }

    /** @param Collection<int, AgriculturalActivity> $activities */
    public function assertFullNotebook(Collection $activities): void
    {
        if ($activities->isEmpty()) {
            throw new ReportIssuanceBlockedException(__('No hay actividades registradas en esta campaña.'));
        }

        $this->assertPlotsAvailable($activities);
        $this->assertTreatmentData($activities);
    }

    /**
     * Every activity needs a plot, and a stored plot_id keeps pointing at it after the plot changes owner.
     * Runs first, so no later check reads or reports data of an unavailable plot.
     *
     * @param Collection<int, AgriculturalActivity> $activities
     */
    private function assertPlotsAvailable(Collection $activities): void
    {
        $this->block($activities, fn (AgriculturalActivity $activity) => $this->hasOwnPlot($activity)
            ? []
            : [__('Parcela no disponible')]);
    }

    /** Compared with the activity owner, not the session: queued jobs have none. */
    private function hasOwnPlot(AgriculturalActivity $activity): bool
    {
        $plotOwner = $activity->plot?->viticulturist_id;

        return $plotOwner !== null && (int) $plotOwner === (int) $activity->viticulturist_id;
    }

    /** @param Collection<int, AgriculturalActivity> $activities */
    private function assertTreatmentData(Collection $activities): void
    {
        $this->block($activities, fn (AgriculturalActivity $activity) => $activity->activity_type === 'phytosanitary'
            ? $this->treatmentProblems($activity)
            : []);
    }

    /** @return list<string> */
    private function treatmentProblems(AgriculturalActivity $activity): array
    {
        $treatment = $activity->phytosanitaryTreatment;

        if (! $treatment) {
            return [__('Tratamiento sin datos')];
        }

        $problems = [];

        $product = $treatment->visibleProductFor($activity->viticulturist_id);

        if (! $product) {
            $problems[] = __('Producto no disponible');
        } else {
            if (trim((string) $product->registration_number) === '') {
                $problems[] = __('Falta el número de registro');
            }
            // Zero is a recorded interval; only an absent value blocks.
            if ($product->withdrawal_period_days === null) {
                $problems[] = __('Falta el plazo de seguridad');
            }
        }

        if ($treatment->dose_per_hectare === null) {
            $problems[] = __('Falta la dosis');
        }
        if ($treatment->area_treated === null) {
            $problems[] = __('Falta la superficie tratada');
        }

        return $problems;
    }

    /**
     * @param Collection<int, AgriculturalActivity>              $activities
     * @param callable(AgriculturalActivity): array<int, string> $problemsOf
     */
    private function block(Collection $activities, callable $problemsOf): void
    {
        $blocked = $activities
            ->map(function (AgriculturalActivity $activity) use ($problemsOf) {
                $problems = $problemsOf($activity);

                if ($problems === []) {
                    return null;
                }

                $label = array_filter([
                    '#'.$activity->id,
                    $activity->activity_date->format('d/m/Y'),
                    $this->hasOwnPlot($activity) ? $activity->plot->name : null,
                ]);

                return implode(' ', $label).': '.implode(', ', $problems);
            })
            ->filter()
            ->values();

        if ($blocked->isEmpty()) {
            return;
        }

        $message = __('No se puede emitir el informe. Revisa estas actividades:').' '
            .$blocked->take(self::LISTED_ACTIVITIES)->implode('; ');

        if ($blocked->count() > self::LISTED_ACTIVITIES) {
            $message .= '; '.__('y :count más.', ['count' => $blocked->count() - self::LISTED_ACTIVITIES]);
        }

        throw new ReportIssuanceBlockedException($message);
    }
}
