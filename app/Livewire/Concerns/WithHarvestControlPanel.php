<?php

namespace App\Livewire\Concerns;

use App\Models\GrapeReceptionBatch;
use App\Models\Plot;
use App\Models\PlotPlanting;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

trait WithHarvestControlPanel
{
    use WithHarvestWithdrawalCheck;

    // Plantaciones y contenedores disponibles. #[Locked]: Livewire restaura los modelos por las claves
    // de la petición anterior, así que una actualización del cliente desharía la revalidación.
    #[Locked]
    public $availablePlantings = [];

    public $availableContainers = [];

    // Panel de control de límite y rendimiento
    #[Locked]
    public $selectedPlanting = null;

    #[Locked]
    public $estimatedYield = null;

    public float $totalHarvestedInCampaign = 0;

    public $harvestLimitInfo = null;

    public $yieldVarianceInfo = null;

    public float $wineryReceivedKg = 0;

    /**
     * Livewire reconstruye las colecciones y modelos públicos solo por clave y sin relaciones, y
     * sin volver a comprobar la titularidad: entre peticiones la parcela pudo cambiar de dueño o
     * la plantación de parcela. Se descarta antes de cargar la variedad.
     */
    public function hydrateWithHarvestControlPanel(): void
    {
        if ($this->plot_id && ! $this->ownedPlot($this->plot_id)) {
            $this->clearPlotSelection();
        } else {
            $this->dropPlantingsOutsideSelection();
        }

        if ($this->availablePlantings instanceof EloquentCollection) {
            $this->availablePlantings->loadMissing('grapeVariety');
        }

        $this->selectedPlanting?->loadMissing(['grapeVariety', 'plot']);
    }

    public function updatedTotalWeight(): void
    {
        $this->calculateYield();
        $this->calculateTotalValue();
        $this->updateControlPanelData();
    }

    public function updatedPlotPlantingId(): void
    {
        $this->calculateYield();
        $this->loadControlPanelData();
    }

    public function updatedPricePerKg(): void
    {
        $this->calculateTotalValue();
    }

    /** Misma regla de titularidad que aplican al guardar plotOwnershipRule() y revalidateWriteTargets(). */
    protected function ownedPlotsQuery(): Builder
    {
        return Plot::query()->where('viticulturist_id', Auth::id());
    }

    /** Plantaciones legibles: las de la parcela seleccionada, y solo si es del usuario. */
    protected function selectedPlotPlantingsQuery(): Builder
    {
        return PlotPlanting::query()
            ->where('plot_id', is_scalar($this->plot_id) ? $this->plot_id : null)
            ->whereIn('plot_id', $this->ownedPlotsQuery()->select('id'));
    }

    protected function authorizedPlanting(): ?PlotPlanting
    {
        if (! is_scalar($this->plot_planting_id) || ! ctype_digit((string) $this->plot_planting_id)) {
            return null;
        }

        $planting = $this->selectedPlotPlantingsQuery()->find((int) $this->plot_planting_id);

        return $planting instanceof PlotPlanting ? $planting : null;
    }

    protected function clearPlotSelection(): void
    {
        $this->plot_id = '';
        $this->availablePlantings = [];
        $this->resetWithdrawalWarning();
        $this->clearPlantingSelection();
    }

    protected function clearPlantingSelection(): void
    {
        $this->plot_planting_id = '';
        $this->yield_per_hectare = '';
        $this->clearControlPanelData();
    }

    protected function clearControlPanelData(): void
    {
        $this->selectedPlanting = null;
        $this->estimatedYield = null;
        $this->harvestLimitInfo = null;
        $this->yieldVarianceInfo = null;
        $this->totalHarvestedInCampaign = 0;
        $this->wineryReceivedKg = 0;
    }

    protected function calculateYield(): void
    {
        $planting = $this->total_weight ? $this->authorizedPlanting() : null;

        $this->yield_per_hectare = $planting && $planting->area_planted > 0
            ? round($this->total_weight / $planting->area_planted, 3)
            : '';
    }

    protected function calculateTotalValue(): void
    {
        if (! $this->total_weight || ! $this->price_per_kg) {
            $this->total_value = '';

            return;
        }

        $this->total_value = round($this->total_weight * $this->price_per_kg, 3);
    }

    protected function loadControlPanelData(): void
    {
        if (! is_scalar($this->plot_planting_id) || ! $this->plot_planting_id || ! $this->campaign_id) {
            $this->clearControlPanelData();

            return;
        }

        $this->selectedPlanting = $this->authorizedPlanting()?->load(['grapeVariety', 'plot']);

        if (! $this->selectedPlanting) {
            $this->clearPlantingSelection();

            return;
        }

        $this->estimatedYield = $this->selectedPlanting->getEstimatedYieldForCampaign($this->campaign_id);

        // Año de vendimia: preferir harvest_start_date, sino campaña
        $vintage = $this->harvest_start_date
            ? (int) Carbon::parse($this->harvest_start_date)->year
            : (\App\Models\Campaign::find($this->campaign_id)->year ?? now()->year);

        $this->totalHarvestedInCampaign = (float) $this->selectedPlanting->getTotalViticulturistYieldForVintage($vintage, Auth::id());

        $this->wineryReceivedKg = (float) GrapeReceptionBatch::where('viticulturist_id', Auth::id())
            ->where('plot_planting_id', $this->selectedPlanting->id)
            ->where('vintage_year', $vintage)
            ->sum('total_weight_kg');

        // In Edit: subtract the current harvest weight to avoid double-counting the record being edited
        if (property_exists($this, 'harvest') && $this->harvest && $this->harvest->id) {
            $this->totalHarvestedInCampaign = max(0, $this->totalHarvestedInCampaign - (float) $this->harvest->total_weight);
        }

        $effectiveLimit = $this->selectedPlanting->effectiveHarvestLimitKg($vintage);
        if ($effectiveLimit !== null) {
            $rawLimit = (float) $this->selectedPlanting->harvest_limit_kg;
            $this->harvestLimitInfo = [
                'limit' => $effectiveLimit,
                'raw_limit' => $rawLimit,
                'age_factor' => $rawLimit > 0 ? round($effectiveLimit / $rawLimit * 100) : 100,
                'harvested' => $this->totalHarvestedInCampaign,
                'remaining' => max(0, $effectiveLimit - $this->totalHarvestedInCampaign),
                'percentage' => $effectiveLimit > 0
                    ? round(($this->totalHarvestedInCampaign / $effectiveLimit) * 100, 1)
                    : 0,
            ];
        } else {
            $this->harvestLimitInfo = null;
        }

        $this->updateControlPanelData();
    }

    protected function updateControlPanelData(): void
    {
        if (! $this->selectedPlanting || ! $this->campaign_id) {
            return;
        }

        $newWeight = (float) ($this->total_weight ?: 0);

        if ($this->harvestLimitInfo) {
            $limit = $this->harvestLimitInfo['limit'];
            $newTotal = $this->totalHarvestedInCampaign + $newWeight;
            $this->harvestLimitInfo['new_total'] = $newTotal;
            $this->harvestLimitInfo['new_remaining'] = max(0, round($limit - $newTotal, 3));
            $this->harvestLimitInfo['new_percentage'] = $limit > 0 ? round(($newTotal / $limit) * 100, 1) : null;
            $this->harvestLimitInfo['exceeds'] = $newTotal > $limit;
        }

        $this->yieldVarianceInfo = $this->estimatedYield
            ? $this->selectedPlanting->getYieldVariance($this->campaign_id, $newWeight)
            : null;
    }

    private function dropPlantingsOutsideSelection(): void
    {
        if ($this->availablePlantings instanceof EloquentCollection) {
            $this->availablePlantings = $this->availablePlantings->where('plot_id', (int) $this->plot_id)->values();
        }

        if ($this->plot_planting_id && ! $this->authorizedPlanting()) {
            $this->clearPlantingSelection();
        }
    }
}
