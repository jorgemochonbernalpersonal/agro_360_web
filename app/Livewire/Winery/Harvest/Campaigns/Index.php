<?php

namespace App\Livewire\Winery\Harvest\Campaigns;

use App\Livewire\Concerns\WithHarvestCampaignAuthorization;
use App\Livewire\Winery\AbstractIndex;
use App\Models\Campaign;
use App\Models\GrapeReceptionBatch;
use Illuminate\Database\Eloquent\Builder;

class Index extends AbstractIndex
{
    use WithHarvestCampaignAuthorization;

    public string $search = '';

    public string $yearFilter = '';

    protected $queryString = [
        'search' => ['except' => ''],
        'yearFilter' => ['except' => ''],
    ];

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingYearFilter(): void
    {
        $this->resetPage();
    }

    public function toggleActive(int $campaignId): void
    {
        $campaign = $this->withLockedCampaign('update', $campaignId, function (Campaign $campaign) {
            $campaign->active ? $campaign->update(['active' => false]) : $campaign->activate();

            return $campaign;
        });

        if ($campaign->active) {
            $this->toastSuccess("Campaña {$campaign->year} activada como campaña actual.");
        } else {
            $this->toastSuccess("Campaña {$campaign->year} cerrada.");
        }
    }

    public function delete(int $campaignId): void
    {
        $deleted = $this->withLockedCampaign('delete', $campaignId, function (Campaign $campaign) {
            // Las recepciones de bodega (grape_reception_batches) no llevan activity_id
            // — se crean directamente desde la API de recepción, sin agricultural_activity
            // asociada — así que activities() no las ve. Sin esta comprobación,
            // una campaña con recepciones pero sin actividades pasaba el guard y el
            // cascade de campaign_id borraba en bloque sus lotes de recepción (registros
            // INFOVI/SICILIE).
            $hasBatches = GrapeReceptionBatch::where('campaign_id', $campaign->id)->exists();

            if ($campaign->activities()->exists() || $hasBatches) {
                return false;
            }

            return $campaign->delete();
        });

        if ($deleted) {
            $this->toastSuccess(__('Campaña eliminada correctamente.'));
        } else {
            $this->toastError(__('No se puede eliminar una campaña con recepciones registradas.'));
        }
    }

    protected function filterDefaults(): array
    {
        return ['search' => '', 'yearFilter' => ''];
    }

    /** @return \Illuminate\Database\Eloquent\Builder<\App\Models\Campaign> */
    protected function baseQuery(): Builder
    {
        return Campaign::forViticulturist($this->wineryId())->withCount('activities');
    }

    /** @param \Illuminate\Database\Eloquent\Builder<\App\Models\Campaign> $query */
    protected function applyFilters(Builder $query): void
    {
        if ($this->search) {
            $term = '%'.mb_strtolower($this->search).'%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(description) LIKE ?', [$term]);
            });
        }

        if ($this->yearFilter) {
            $query->forYear((int) $this->yearFilter);
        }
    }

    protected function applyOrderBy(Builder $query): void
    {
        $query->orderBy('year', 'desc');
    }

    protected function defaultOrderBy(): array
    {
        return ['year', 'desc'];
    }

    protected function perPage(): int
    {
        return 15;
    }

    protected function viewData(mixed $entries): array
    {
        $years = Campaign::forViticulturist($this->wineryId())
            ->select('year')
            ->distinct()
            ->orderBy('year', 'desc')
            ->pluck('year');

        $base = Campaign::forViticulturist($this->wineryId());
        $stats = [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->where('active', true)->count(),
            'cerradas' => (clone $base)->where('active', false)->count(),
            'locked' => (clone $base)->whereNotNull('locked_at')->count(),
        ];

        return [
            'campaigns' => $entries,
            'years' => $years,
            'stats' => $stats,
        ];
    }
}
