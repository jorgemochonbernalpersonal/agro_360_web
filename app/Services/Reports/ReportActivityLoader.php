<?php

namespace App\Services\Reports;

use App\Models\AgriculturalActivity;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Single source of the data that official reports validate, print and sign.
 *
 * Relations are loaded with every column on purpose: a column left out reads as missing data.
 */
class ReportActivityLoader
{
    private const PHYTOSANITARY_RELATIONS = [
        'phytosanitaryTreatment.product',
        'plot.sigpacCodes',
        'plot.sigpacUses',
        'plotPlanting.grapeVariety',
        'crewMember',
    ];

    private const NOTEBOOK_RELATIONS = [
        ...self::PHYTOSANITARY_RELATIONS,
        'fertilization',
        'irrigation',
        'culturalWork',
        'observation',
        'harvest',
        'machinery',
    ];

    /** @return Builder<AgriculturalActivity> */
    public function phytosanitaryQuery(int $userId, Carbon $startDate, Carbon $endDate): Builder
    {
        return AgriculturalActivity::ofType('phytosanitary')
            ->forUser($userId)
            ->whereBetween('activity_date', [$startDate, $endDate])
            ->with($this->ownedBy($userId, self::PHYTOSANITARY_RELATIONS))
            ->orderBy('activity_date');
    }

    /** @return Builder<AgriculturalActivity> */
    public function notebookQuery(int $userId, int $campaignId, ?string $startDate = null, ?string $endDate = null): Builder
    {
        return AgriculturalActivity::forUser($userId)
            ->forCampaign($campaignId)
            ->when($startDate && $endDate, fn ($query) => $this->withinPeriod($query, Carbon::parse($startDate), Carbon::parse($endDate)))
            ->with($this->ownedBy($userId, self::NOTEBOOK_RELATIONS))
            ->orderBy('activity_date')
            ->orderBy('agricultural_activities.id');
    }

    /**
     * Registered in the period, or a harvest whose real picking overlaps it. The OR is grouped so it
     * never bypasses the owner and campaign filters; whereHas cannot duplicate a row. Pickings with
     * inconsistent dates (end before start) are never matched by overlap: no date is inferred.
     *
     * @param Builder<AgriculturalActivity> $query
     */
    private function withinPeriod(Builder $query, Carbon $start, Carbon $end): void
    {
        $query->where(fn (Builder $period) => $period
            ->whereBetween('activity_date', [$start, $end])
            ->orWhere(fn (Builder $picking) => $picking
                ->where('activity_type', 'harvest')
                ->whereHas('harvest', fn ($harvest) => $harvest
                    ->whereDate('harvest_start_date', '<=', $end)
                    ->whereRaw('COALESCE(harvest_end_date, harvest_start_date) >= harvest_start_date')
                    ->whereRaw('COALESCE(harvest_end_date, harvest_start_date) >= ?', [$start->toDateString()]))));
    }

    /**
     * A stored crew_id may point to another user's crew. Both queries are limited to the
     * activities of $userId, so this equals crew.viticulturist_id = activity.viticulturist_id.
     *
     * @param list<string> $relations
     *
     * @return array<int|string, mixed>
     */
    private function ownedBy(int $userId, array $relations): array
    {
        return [...$relations, 'crew' => fn ($crew) => $crew->where('viticulturist_id', $userId)];
    }
}
