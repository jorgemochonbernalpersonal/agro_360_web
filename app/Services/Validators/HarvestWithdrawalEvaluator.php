<?php

namespace App\Services\Validators;

use App\Models\AgriculturalActivity;
use Carbon\CarbonInterface;

/**
 * Single verdict of the safety period (plazo de seguridad) of a harvest, shared by the harvest
 * forms and PAC.
 *
 * Contract:
 * - The harvest is the real picking, start..end (end defaults to start). The registration date
 *   (activity_date) is administrative and never takes part.
 * - A treatment applies when it was made on or before the last picking day. A later one never
 *   affects that picking.
 * - safe_date = application date + withdrawal_period_days (as the products declare it). Picking
 *   on the safe date itself is allowed; a treatment restricts the picking when its safe date is
 *   later than the first picking day and later than its own application date.
 * - An unknown withdrawal period or unreliable dates are UNVERIFIABLE, never zero days and never
 *   COMPLIANT.
 *
 * The rows hold internal data (activity, product). Each consumer decides what its reader may see.
 */
class HarvestWithdrawalEvaluator
{
    public const COMPLIANT = 'compliant';

    public const NON_COMPLIANT = 'non_compliant';

    public const UNVERIFIABLE = 'unverifiable';

    public const ROW_BLOCKING = 'blocking';

    public const ROW_UNVERIFIABLE = 'unverifiable';

    public const ROW_CLEAR = 'clear';

    /**
     * Every phytosanitary application of the plot, with the date from which it allows harvesting.
     * A null safe date means the period cannot be verified; it must never be read as zero.
     *
     * @return list<array{activity: AgriculturalActivity, safe_date: \Carbon\Carbon|null}>
     */
    public function restrictions(int $plotId, ?CarbonInterface $until = null): array
    {
        $activities = AgriculturalActivity::where('plot_id', $plotId)
            ->where('activity_type', 'phytosanitary')
            ->when($until, fn ($query) => $query->where('activity_date', '<=', $until))
            ->orderBy('activity_date')
            ->orderBy('id')
            ->with(['phytosanitaryTreatment.product'])
            ->get();
        $restrictions = [];

        foreach ($activities as $activity) {
            $period = $activity->phytosanitaryTreatment?->product?->withdrawal_period_days;
            $restrictions[] = [
                'activity' => $activity,
                'safe_date' => $period === null ? null : $activity->activity_date->copy()->addDays($period),
            ];
        }

        return $restrictions;
    }

    /**
     * @return array{
     *     status: string,
     *     reason: string|null,
     *     start: CarbonInterface|null,
     *     end: CarbonInterface|null,
     *     rows: list<array{activity: AgriculturalActivity, safe_date: \Carbon\Carbon|null, state: string}>
     * }
     */
    public function evaluate(int $plotId, ?CarbonInterface $start, ?CarbonInterface $end = null): array
    {
        if (! $start) {
            return $this->verdict(self::UNVERIFIABLE, 'missing_start');
        }

        $start = $start->copy()->startOfDay();
        $end = $end ? $end->copy()->startOfDay() : $start;

        if ($end->lt($start)) {
            return $this->verdict(self::UNVERIFIABLE, 'inconsistent_dates', $start, $end);
        }

        $rows = array_map(
            fn (array $row) => $row + ['state' => $this->stateOf($row, $start)],
            $this->restrictions($plotId, $end)
        );
        $states = array_column($rows, 'state');

        return $this->verdict(match (true) {
            in_array(self::ROW_BLOCKING, $states, true) => self::NON_COMPLIANT,
            in_array(self::ROW_UNVERIFIABLE, $states, true) => self::UNVERIFIABLE,
            default => self::COMPLIANT,
        }, null, $start, $end, $rows);
    }

    /**
     * @param array{activity: AgriculturalActivity, safe_date: \Carbon\Carbon|null} $row
     */
    private function stateOf(array $row, CarbonInterface $start): string
    {
        $safeDate = $row['safe_date'];

        if ($safeDate === null) {
            return self::ROW_UNVERIFIABLE;
        }

        $restricts = $safeDate->gt($start) && $safeDate->gt($row['activity']->activity_date);

        return $restricts ? self::ROW_BLOCKING : self::ROW_CLEAR;
    }

    private function verdict(string $status, ?string $reason, ?CarbonInterface $start = null, ?CarbonInterface $end = null, array $rows = []): array
    {
        return ['status' => $status, 'reason' => $reason, 'start' => $start, 'end' => $end, 'rows' => $rows];
    }
}
