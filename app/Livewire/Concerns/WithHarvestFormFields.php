<?php

namespace App\Livewire\Concerns;

use App\Models\Campaign;
use App\Models\Crew;
use App\Models\CrewMember;
use App\Models\Machinery;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\User;

trait WithHarvestFormFields
{
    public $plot_id = '';

    public $plot_planting_id = '';

    public $container_id = '';

    public $activity_date = '';

    public $harvest_start_date = '';

    public $harvest_end_date = '';

    public $total_weight = '';

    public $yield_per_hectare = '';

    public $baume_degree = '';

    public $brix_degree = '';

    public $acidity_level = '';

    public $ph_level = '';

    public $potential_alcohol = '';

    public $color_rating = '';

    public $aroma_rating = '';

    public $health_status = '';

    public $destination_type = '';

    public $destination = '';

    public $transport_document_number = '';

    public $destination_rega_code = '';

    public $vehicle_plate = '';

    public $buyer_name = '';

    public $harvest_ticket_number = '';

    public $sanitary_state_grapes = '';

    public $sanitary_state_agraces = '';

    public $sanitary_state_botrytis = '';

    public $sanitary_state_oidium = '';

    public $sanitary_state_mildew = '';

    public $price_per_kg = '';

    public $total_value = '';

    public $workType = '';

    public $crew_id = '';

    public $crew_member_id = '';

    public $machinery_id = '';

    public $weather_conditions = '';

    public $temperature = '';

    public $notes = '';

    public $campaign_id = '';

    public function updatedPlotId($value): void
    {
        $this->resetWithdrawalWarning();

        if (! $value) {
            $this->clearPlotSelection();

            return;
        }

        $plot = $this->ownedPlot($value);

        if (! $plot) {
            $this->clearPlotSelection();
            $this->addError('plot_id', __('La parcela seleccionada no es válida.'));

            return;
        }

        $this->dropPlantingOfAnotherPlot($plot->id);

        $this->availablePlantings = PlotPlanting::where('plot_id', $plot->id)
            ->where('status', 'active')
            ->with('grapeVariety')
            ->get();

        if ($this->availablePlantings->count() === 1) {
            $this->plot_planting_id = $this->availablePlantings->first()->id;
            $this->loadControlPanelData();
        } else {
            $this->onMultiplePlantingsInUpdatedPlot();
            $this->clearControlPanelData();
        }

        $this->checkWithdrawalPeriods();
        $this->calculateYield();
    }

    protected function onMultiplePlantingsInUpdatedPlot(): void {}

    /**
     * A planting belongs to exactly one plot (plot_plantings.plot_id), so the selected one must
     * be a planting of the selected plot. Checked on save: the dropdown is only a convenience.
     */
    protected function plantingOfSelectedPlotRule(): array
    {
        return array_merge(['bail', 'integer'], $this->plotPlantingOwnershipRule(required: true), [
            function ($attribute, $value, $fail) {
                if (! PlotPlanting::whereKey($value)->where('plot_id', $this->plot_id)->exists()) {
                    $fail(__('La plantación seleccionada no es válida.'));
                }
            },
        ]);
    }

    protected function validateWorkType(): bool
    {
        if (! $this->workType) {
            $this->addError('workType', __('Debes seleccionar quién realizó el trabajo.'));

            return false;
        }

        if ($this->workType === 'crew' && ! $this->crew_id) {
            $this->addError('crew_id', __('Debes seleccionar un equipo.'));

            return false;
        }

        if ($this->workType === 'individual' && ! $this->crew_member_id) {
            $this->addError('crew_member_id', __('Debes seleccionar un viticultor.'));

            return false;
        }

        return true;
    }

    protected function resolveCrewMemberId(User $user, ?int $existing = null): ?int
    {
        if ($this->workType === 'individual' && $this->crew_member_id) {
            $crewMember = CrewMember::firstOrCreate(
                ['viticulturist_id' => $this->crew_member_id, 'assigned_by' => $user->id],
                ['crew_id' => null]
            );

            return $crewMember->id;
        }

        if ($this->workType === 'crew') {
            return null;
        }

        return $existing;
    }

    protected function buildActivityData(?int $crewMemberId): array
    {
        return [
            'plot_id' => $this->plot_id,
            'campaign_id' => $this->campaign_id,
            'activity_date' => $this->activity_date,
            'crew_id' => $this->workType === 'crew' ? $this->crew_id : null,
            'crew_member_id' => $crewMemberId,
            'machinery_id' => $this->machinery_id ?: null,
            'weather_conditions' => $this->weather_conditions,
            'temperature' => $this->temperature ?: null,
            'notes' => $this->notes,
        ];
    }

    protected function buildHarvestData(): array
    {
        return [
            'plot_planting_id' => $this->plot_planting_id,
            'container_id' => $this->container_id ?: null,
            'harvest_start_date' => $this->harvest_start_date,
            'harvest_end_date' => $this->harvest_end_date ?: null,
            'total_weight' => $this->total_weight,
            'yield_per_hectare' => $this->yield_per_hectare,
            'baume_degree' => $this->baume_degree ?: null,
            'brix_degree' => $this->brix_degree ?: null,
            'acidity_level' => $this->acidity_level ?: null,
            'ph_level' => $this->ph_level ?: null,
            'potential_alcohol' => $this->potential_alcohol ?: null,
            'color_rating' => $this->color_rating ?: null,
            'aroma_rating' => $this->aroma_rating ?: null,
            'health_status' => $this->health_status ?: null,
            'destination_type' => $this->destination_type ?: null,
            'destination' => $this->destination ?: null,
            'transport_document_number' => $this->transport_document_number ?: null,
            'destination_rega_code' => $this->destination_rega_code ?: null,
            'vehicle_plate' => $this->vehicle_plate ?: null,
            'buyer_name' => $this->buyer_name ?: null,
            'price_per_kg' => $this->price_per_kg ?: null,
            'total_value' => $this->total_value ?: null,
            'harvest_ticket_number' => $this->harvest_ticket_number ?: null,
            'sanitary_state_grapes' => $this->sanitary_state_grapes !== '' ? $this->sanitary_state_grapes : null,
            'sanitary_state_agraces' => $this->sanitary_state_agraces !== '' ? $this->sanitary_state_agraces : null,
            'sanitary_state_botrytis' => $this->sanitary_state_botrytis !== '' ? $this->sanitary_state_botrytis : null,
            'sanitary_state_oidium' => $this->sanitary_state_oidium !== '' ? $this->sanitary_state_oidium : null,
            'sanitary_state_mildew' => $this->sanitary_state_mildew !== '' ? $this->sanitary_state_mildew : null,
        ];
    }

    protected function harvestFormRenderData(User $user): array
    {
        return [
            'plots' => Plot::forUser($user)
                ->where('active', true)
                ->whereHas('plantings', fn ($q) => $q->where('status', 'active'))
                ->orderBy('name')
                ->get(),
            'crews' => Crew::where('viticulturist_id', $user->id)->orderBy('name')->get(),
            'machinery' => Machinery::forViticulturist($user->id)->active()->orderBy('name')->get(),
            'campaign' => Campaign::find($this->campaign_id),
            'allViticulturists' => $this->viticulturists,
        ];
    }

    protected function harvestBaseRules(): array
    {
        $rules = [
            'plot_id' => array_merge(['bail', 'integer'], $this->plotOwnershipRule()),
            'plot_planting_id' => $this->plantingOfSelectedPlotRule(),
            'container_id' => $this->ownedContainerRule(required: false),
            'campaign_id' => $this->campaignOwnershipRule(),
            'activity_date' => 'required|date_format:Y-m-d',
            'harvest_start_date' => 'required|date_format:Y-m-d',
            'harvest_end_date' => 'nullable|date_format:Y-m-d|after_or_equal:harvest_start_date',
            'total_weight' => 'required|numeric|min:0.01',
            'yield_per_hectare' => 'nullable|numeric|min:0',
            'baume_degree' => 'nullable|numeric|min:0|max:20',
            'brix_degree' => 'nullable|numeric|min:0|max:40',
            'acidity_level' => 'nullable|numeric|min:0|max:20',
            'ph_level' => 'nullable|numeric|min:0|max:14',
            'potential_alcohol' => 'nullable|numeric|min:0|max:25',
            'color_rating' => 'nullable|in:excelente,bueno,aceptable,deficiente',
            'aroma_rating' => 'nullable|in:excelente,bueno,aceptable,deficiente',
            'health_status' => 'nullable|in:sano,daño_leve,daño_moderado,daño_grave',
            'harvest_ticket_number' => 'nullable|string|max:50',
            'sanitary_state_grapes' => 'nullable|numeric|min:0|max:100',
            'sanitary_state_agraces' => 'nullable|numeric|min:0|max:100',
            'sanitary_state_botrytis' => 'nullable|numeric|min:0|max:100',
            'sanitary_state_oidium' => 'nullable|numeric|min:0|max:100',
            'sanitary_state_mildew' => 'nullable|numeric|min:0|max:100',
            'destination' => 'nullable|string|max:255',
            'vehicle_plate' => 'nullable|string|max:20',
            'buyer_name' => 'nullable|string|max:255',
            'price_per_kg' => 'nullable|numeric|min:0',
            'total_value' => 'nullable|numeric|min:0',
            'machinery_id' => $this->machineryOwnershipRule(),
            'weather_conditions' => 'nullable|string|max:255',
            'temperature' => 'nullable|numeric',
            'notes' => 'nullable|string',
        ];

        if ($this->hasActiveWithdrawal) {
            $rules['withdrawalAcknowledged'] = 'required|accepted';
            $rules['withdrawalReason'] = 'required|string|min:20';
        }

        return $rules;
    }

    /**
     * El plot_id llega del cliente: una parcela ajena y una inexistente se tratan igual para no
     * revelar su existencia, con la misma regla de titularidad que se aplica al guardar.
     */
    private function ownedPlot(mixed $plotId): ?Plot
    {
        if (! is_scalar($plotId) || ! ctype_digit((string) $plotId)) {
            return null;
        }

        return $this->ownedPlotsQuery()->find((int) $plotId);
    }

    private function dropPlantingOfAnotherPlot(mixed $plotId): void
    {
        if ($this->plot_planting_id && ! PlotPlanting::whereKey($this->plot_planting_id)->where('plot_id', $plotId)->exists()) {
            $this->plot_planting_id = '';
        }
    }
}
