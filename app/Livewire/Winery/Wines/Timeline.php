<?php

namespace App\Livewire\Winery\Wines;

use App\Models\Wine;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
class Timeline extends Component
{
    #[Url]
    public string $vintageFilter = '';

    #[Url]
    public string $typeFilter = '';

    public function render()
    {
        $wines = Wine::forUser(Auth::id())
            ->with([
                'processDetails' => fn ($q) => $q->orderBy('start_date'),
                'oenologist',
                'bottlings',
            ])
            ->whereIn('status', ['in_progress', 'aged', 'bottled'])
            ->when($this->vintageFilter, fn ($q) => $q->where('vintage', $this->vintageFilter))
            ->when($this->typeFilter, fn ($q) => $q->where('wine_type', $this->typeFilter))
            ->orderBy('vintage', 'desc')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn (Wine $wine) => $this->withPhaseSummary($wine));

        $grouped = $wines->groupBy('status');

        $vintages = Wine::forUser(Auth::id())
            ->whereNotNull('vintage')
            ->distinct()
            ->orderBy('vintage', 'desc')
            ->pluck('vintage');

        $statusLabels = [
            'in_progress' => __('En Proceso'),
            'aged' => __('En Crianza'),
            'bottled' => __('Embotellado'),
        ];

        $statusColors = [
            'in_progress' => 'blue',
            'aged' => 'amber',
            'bottled' => 'agro',
        ];

        return view('livewire.winery.wines.timeline', [
            'grouped' => $grouped,
            'vintages' => $vintages,
            'types' => Wine::wineTypeOptions(),
            'statusLabels' => $statusLabels,
            'statusColors' => $statusColors,
        ]);
    }

    /**
     * La fase en curso es la última cuyo inicio ya ha llegado. Las de inicio futuro están
     * programadas: no son la fase actual ni cuentan días en fase.
     */
    private function withPhaseSummary(Wine $wine): Wine
    {
        [$started, $scheduled] = $wine->processDetails->partition(fn ($process) => $process->start_date->lte(today()));
        $currentProcess = $started->last();
        $noProcesses = $wine->processDetails->isEmpty();

        $wine->setRelation('currentProcess', $currentProcess);
        $wine->setRelation('scheduledProcesses', $scheduled);

        $wine->current_phase_label = $currentProcess->process_type_label
            ?? ($noProcesses ? 'Sin proceso registrado' : __('Sin fase iniciada'));
        $wine->current_phase_type = $currentProcess->process_type ?? 'pending';
        $wine->days_total = $wine->created_at ? (int) $wine->created_at->diffInDays(now()) : null;
        $wine->days_in_phase = match (true) {
            $currentProcess !== null => (int) $currentProcess->start_date->diffInDays(now()),
            $noProcesses => $wine->days_total,
            default => null,
        };

        return $wine;
    }
}
