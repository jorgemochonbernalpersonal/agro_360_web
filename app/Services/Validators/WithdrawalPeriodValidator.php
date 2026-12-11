<?php

namespace App\Services\Validators;

use App\Models\AgriculturalActivity;
use App\Models\Harvest;
use App\Models\Plot;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Validador de plazo de seguridad para cosechas
 *
 * Verifica que se respete el plazo de seguridad de productos fitosanitarios
 * antes de permitir la cosecha (Real Decreto 1311/2012).
 *
 * La restricción sigue a la parcela aunque cambie de titular; la identidad de un
 * tratamiento solo se muestra a quien lo registró.
 */
class WithdrawalPeriodValidator
{
    private const PREVIOUS_NOTICE = 'Existe una restricción de seguridad pendiente por un tratamiento anterior de esta parcela.';

    private const DATES_NOTICE = 'No se puede verificar el plazo de seguridad: faltan fechas reales de vendimia fiables.';

    private const UNVERIFIABLE_NOTICE = 'No se puede verificar el plazo de seguridad de un tratamiento';

    public function __construct(private ?HarvestWithdrawalEvaluator $evaluator = null)
    {
        $this->evaluator ??= new HarvestWithdrawalEvaluator;
    }

    /**
     * Aviso neutro para una restricción que viene de un tratamiento de otra cuenta.
     */
    public static function previousRestrictionNotice(?CarbonInterface $safeDate = null): string
    {
        return $safeDate
            ? self::PREVIOUS_NOTICE." No cosechar antes del {$safeDate->format('d/m/Y')}."
            : self::PREVIOUS_NOTICE;
    }

    public static function unverifiableNotice(bool $own): string
    {
        return self::UNVERIFIABLE_NOTICE.($own ? ' de esta parcela.' : ' anterior de esta parcela.');
    }

    /**
     * Every phytosanitary application of the plot, with the date from which it allows harvesting.
     * A null safe date means the period cannot be verified; it must never be read as zero.
     *
     * @return list<array{activity: AgriculturalActivity, safe_date: \Carbon\Carbon|null}>
     */
    public function restrictions(int $plotId, ?CarbonInterface $until = null): array
    {
        return $this->evaluator->restrictions($plotId, $until);
    }

    /**
     * Validar plazo de seguridad para una cosecha, sobre las fechas reales de la vendimia.
     * La fecha de registro (activity_date) no interviene en el veredicto.
     *
     * @return array ['is_valid' => bool, 'status' => string, 'errors' => array, 'warnings' => array, 'last_treatment' => array|null]
     */
    public function validateHarvest(Harvest $harvest): array
    {
        $activity = $harvest->activity;
        if (! $activity || ! $activity->plot) {
            return $this->result(['Cosecha sin parcela asociada'], [], null, HarvestWithdrawalEvaluator::UNVERIFIABLE);
        }

        $reader = $activity->viticulturist_id;
        $ownsPlot = $activity->plot->viticulturist_id === $reader;
        $evaluation = $this->evaluator->evaluate($activity->plot->id, $harvest->harvest_start_date, $harvest->harvest_end_date);

        if ($evaluation['reason']) {
            return $this->result([self::DATES_NOTICE], [], null, $evaluation['status']);
        }

        $harvestDate = $evaluation['start'];
        $rows = collect($evaluation['rows']);
        $errors = $rows
            ->filter(fn (array $row) => $row['state'] === HarvestWithdrawalEvaluator::ROW_UNVERIFIABLE)
            ->map(fn (array $row) => self::unverifiableNotice($row['activity']->viticulturist_id === $reader))
            ->unique()
            ->values()
            ->all();
        $blocking = $rows->filter(fn (array $row) => $row['state'] === HarvestWithdrawalEvaluator::ROW_BLOCKING);
        $governing = $this->governing($blocking->isNotEmpty() ? $blocking : $rows, $reader);

        if (! $governing) {
            return $this->result($errors, [], null, $evaluation['status']);
        }

        $safeDate = $governing['safe_date'];
        $treated = $governing['activity'];
        $own = $treated->viticulturist_id === $reader;
        $warnings = [];

        if ($blocking->isNotEmpty()) {
            $latestOwn = $rows->last(fn (array $row) => $row['activity']->viticulturist_id === $reader);
            $errors[] = $own
                ? $this->ownError($governing, $harvestDate, $treated->activity_date->eq($latestOwn['activity']->activity_date))
                : self::previousRestrictionNotice($ownsPlot ? $safeDate : null);
        } elseif ($safeDate->lte($harvestDate) && $safeDate->diffInDays($harvestDate) < 3) {
            // The margin reveals the safe date, which only the current plot owner may learn from others.
            $margin = $own || $ownsPlot ? sprintf(' Solo %d día(s) de margen.', $safeDate->diffInDays($harvestDate)) : '';
            $warnings[] = 'Cosecha muy cercana al plazo de seguridad.'.$margin;
        }

        return $this->result($errors, $warnings, $this->describe($governing, $harvestDate, $own, $ownsPlot), $evaluation['status']);
    }

    /**
     * Validar múltiples cosechas
     */
    public function validateHarvests(Collection $harvests): array
    {
        $results = [];
        $totalErrors = 0;
        $totalWarnings = 0;

        foreach ($harvests as $harvest) {
            $validation = $this->validateHarvest($harvest);

            if (! $validation['is_valid']) {
                $totalErrors++;
            }

            if (! empty($validation['warnings'])) {
                $totalWarnings++;
            }

            $results[] = [
                'harvest_id' => $harvest->id,
                'harvest_date' => $harvest->activity->activity_date->format('d/m/Y'),
                'validation' => $validation,
            ];
        }

        return [
            'total_harvests' => $harvests->count(),
            'total_errors' => $totalErrors,
            'total_warnings' => $totalWarnings,
            'results' => $results,
        ];
    }

    /**
     * Calcular fecha mínima de cosecha para una parcela
     *
     * @return array ['min_harvest_date' => Carbon|null, 'last_treatment' => array|null]
     */
    public function getMinimumHarvestDate(int $plotId): array
    {
        $restrictions = collect($this->restrictions($plotId));
        $reader = Plot::whereKey($plotId)->value('viticulturist_id');
        $governing = $this->governing($restrictions, $reader);

        if (! $governing || $restrictions->contains(fn (array $row) => $row['safe_date'] === null)) {
            return [
                'min_harvest_date' => null,
                'last_treatment' => null,
            ];
        }

        $activity = $governing['activity'];
        $treatment = $activity->phytosanitaryTreatment;
        $own = $activity->viticulturist_id === $reader;

        return [
            'min_harvest_date' => $governing['safe_date'],
            'last_treatment' => [
                'date' => $own ? $activity->activity_date : null,
                'product' => $own ? $treatment->productLabelFor($reader) : __('Producto no disponible'),
                'withdrawal_period' => $own ? $treatment->product->withdrawal_period_days : null,
            ],
        ];
    }

    /**
     * The application that allows harvesting the latest. On a tie the reader's own one wins.
     */
    private function governing(Collection $restrictions, ?int $reader): ?array
    {
        return $restrictions
            ->filter(fn (array $row) => $row['safe_date'] !== null)
            ->sort(fn (array $a, array $b) => $this->rank($b, $reader) <=> $this->rank($a, $reader))
            ->first();
    }

    private function rank(array $row, ?int $reader): array
    {
        return [$row['safe_date']->getTimestamp(), (int) ($row['activity']->viticulturist_id === $reader), $row['activity']->id];
    }

    private function ownError(array $governing, CarbonInterface $harvestDate, bool $isLatest): string
    {
        $activity = $governing['activity'];
        $treatment = $activity->phytosanitaryTreatment;
        $product = $treatment->visibleProductFor($activity->viticulturist_id);

        return sprintf(
            'No se puede cosechar: faltan %d día(s) para cumplir el plazo de seguridad. '.
            '%s: %s el %s. Plazo de seguridad: %d días.',
            $harvestDate->diffInDays($governing['safe_date']),
            $isLatest ? 'Último tratamiento' : 'Tratamiento determinante',
            $product ? "{$product->name} ({$product->registration_number})" : $treatment->productLabelFor($activity->viticulturist_id),
            $activity->activity_date->format('d/m/Y'),
            $treatment->product->withdrawal_period_days
        );
    }

    private function describe(array $governing, CarbonInterface $harvestDate, bool $own, bool $ownsPlot): array
    {
        $activity = $governing['activity'];
        $remaining = max(0, (int) $harvestDate->diffInDays($governing['safe_date']));

        return [
            'treatment_date' => $own ? $activity->activity_date->format('d/m/Y') : null,
            'product_name' => $own
                ? $activity->phytosanitaryTreatment->productLabelFor($activity->viticulturist_id)
                : __('Producto no disponible'),
            'withdrawal_period' => $own ? $activity->phytosanitaryTreatment->product->withdrawal_period_days : null,
            'days_since_treatment' => $own ? max(0, (int) $activity->activity_date->diffInDays($harvestDate)) : null,
            'days_remaining' => $own || $ownsPlot ? $remaining : null,
        ];
    }

    private function result(array $errors, array $warnings = [], ?array $lastTreatment = null, ?string $status = null): array
    {
        return [
            'is_valid' => empty($errors),
            'status' => $status ?? ($errors === [] ? HarvestWithdrawalEvaluator::COMPLIANT : HarvestWithdrawalEvaluator::NON_COMPLIANT),
            'errors' => $errors,
            'warnings' => $warnings,
            'last_treatment' => $lastTreatment,
        ];
    }
}
