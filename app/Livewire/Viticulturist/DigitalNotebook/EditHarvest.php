<?php

namespace App\Livewire\Viticulturist\DigitalNotebook;

use App\Exceptions\HarvestStockException;
use App\Livewire\Concerns\WithHarvestControlPanel;
use App\Livewire\Concerns\WithHarvestFormFields;
use App\Livewire\Concerns\WithRoleAwareRedirect;
use App\Livewire\Concerns\WithToastNotifications;
use App\Livewire\Concerns\WithUserFilters;
use App\Livewire\Concerns\WithViticulturistValidation;
use App\Models\Container;
use App\Models\Harvest;
use App\Models\Plot;
use App\Models\PlotPlanting;
use App\Models\User;
use App\Services\ContainerStockService;
use App\Services\HarvestNotebookService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * @property-read mixed $viticulturists
 */
class EditHarvest extends Component
{
    use WithHarvestControlPanel, WithHarvestFormFields, WithRoleAwareRedirect, WithToastNotifications, WithUserFilters, WithViticulturistValidation;

    public $harvest;

    public $harvest_id;

    #[Locked]
    public $original_container_id = null;

    public $edit_notes = '';

    public function mount($harvest): void
    {
        $this->harvest_id = $harvest;
        $this->loadHarvest();
    }

    public function loadHarvest(): void
    {
        $user = Auth::user();

        $this->harvest = Harvest::whereHas('activity', function ($q) use ($user) {
            $q->where('viticulturist_id', $user->id);
        })
            ->with(['activity.plot', 'activity.campaign', 'plotPlanting.grapeVariety'])
            ->findOrFail($this->harvest_id);

        $activity = $this->harvest->activity;

        if (! $user->can('update', $activity)) {
            abort(403, __('No tienes permiso para editar esta actividad.'));
        }

        if ($activity->isLocked()) {
            $this->toastError(__('No se puede editar una actividad bloqueada. Las actividades se bloquean automáticamente después de :days días para cumplimiento PAC.', ['days' => config('activities.lock_days', 7)]));
            $this->viticulturistRoleRedirect('harvests.index');

            return;
        }

        $this->plot_id = $activity->plot_id;
        $this->plot_planting_id = $this->harvest->plot_planting_id;
        $this->activity_date = $activity->activity_date->format('Y-m-d');
        $this->campaign_id = $activity->campaign_id;
        $this->crew_id = $activity->crew_id ?? '';
        $this->crew_member_id = $activity->crew_member_id ?? '';
        $this->machinery_id = $activity->machinery_id ?? '';
        $this->weather_conditions = $activity->weather_conditions ?? '';
        $this->temperature = $activity->temperature ?? '';
        $this->notes = $activity->notes ?? '';

        if ($activity->crew_id) {
            $this->workType = 'crew';
        } elseif ($activity->crew_member_id) {
            $this->workType = 'individual';
        }

        $this->container_id = $this->harvest->container_id ?? '';
        $this->original_container_id = $this->harvest->container_id;
        $this->harvest_start_date = $this->harvest->harvest_start_date->format('Y-m-d');
        $this->harvest_end_date = $this->harvest->harvest_end_date ? $this->harvest->harvest_end_date->format('Y-m-d') : '';
        $this->total_weight = $this->harvest->total_weight;
        $this->yield_per_hectare = $this->harvest->yield_per_hectare;

        $this->loadAvailableContainers();

        $this->baume_degree = $this->harvest->baume_degree ?? '';
        $this->brix_degree = $this->harvest->brix_degree ?? '';
        $this->acidity_level = $this->harvest->acidity_level ?? '';
        $this->ph_level = $this->harvest->ph_level ?? '';
        $this->potential_alcohol = $this->harvest->potential_alcohol ?? '';
        $this->color_rating = $this->harvest->color_rating ?? '';
        $this->aroma_rating = $this->harvest->aroma_rating ?? '';
        $this->health_status = $this->harvest->health_status ?? '';
        $this->destination_type = $this->harvest->destination_type ?? '';
        $this->destination = $this->harvest->destination ?? '';
        $this->transport_document_number = $this->harvest->transport_document_number ?? '';
        $this->destination_rega_code = $this->harvest->destination_rega_code ?? '';
        $this->vehicle_plate = $this->harvest->vehicle_plate ?? '';
        $this->buyer_name = $this->harvest->buyer_name ?? '';
        $this->price_per_kg = $this->harvest->price_per_kg ?? '';
        $this->total_value = $this->harvest->total_value ?? '';
        $this->harvest_ticket_number = $this->harvest->harvest_ticket_number ?? '';
        $this->sanitary_state_grapes = $this->harvest->sanitary_state_grapes ?? '';
        $this->sanitary_state_agraces = $this->harvest->sanitary_state_agraces ?? '';
        $this->sanitary_state_botrytis = $this->harvest->sanitary_state_botrytis ?? '';
        $this->sanitary_state_oidium = $this->harvest->sanitary_state_oidium ?? '';
        $this->sanitary_state_mildew = $this->harvest->sanitary_state_mildew ?? '';
        $this->edit_notes = $this->harvest->edit_notes ?? '';

        $this->updatedPlotId($this->plot_id);
        $this->loadControlPanelData();
    }

    public function updatedContainerId($value): void
    {
        if ($value && $value != $this->original_container_id) {
            $container = Container::where('user_id', auth()->id())->find($value);
            if ($container && $container->hasAvailableCapacity($this->physicalQuantityToMove())) {
                $this->calculateYield();
                $this->calculateTotalValue();
                $this->updateControlPanelData();
            }
        }
    }

    public function update()
    {
        if (! $this->reauthorizeForWrite()) {
            return;
        }

        $this->checkWithdrawalPeriods();
        $this->validate();

        $user = Auth::user();

        if (! $this->validateWorkType()) {
            return;
        }

        $this->authorizeCreateActivityForPlot($this->plot_id);

        try {
            $harvestData = array_merge($this->buildHarvestData(), [
                'edited_at' => now(),
                'edited_by' => $user->id,
                'edit_notes' => $this->edit_notes ?: null,
            ]);

            $saved = DB::transaction(function () use ($harvestData, $user) {
                if (! $this->reauthorizeForWrite() || ! $this->revalidateWriteTargets($user)) {
                    return false;
                }

                $crewMemberId = $this->resolveCrewMemberId($user, $this->harvest->activity->crew_member_id);
                $activityData = array_merge($this->buildActivityData($crewMemberId), [
                    'notes' => $this->buildWithdrawalNotes(),
                ]);

                app(HarvestNotebookService::class)->update($this->harvest, $activityData, $harvestData, $user);

                return true;
            });

            if (! $saved) {
                return;
            }

            $this->toastSuccess(__('Cosecha actualizada correctamente.'));

            return $this->viticulturistRoleRedirect('digital-notebook.harvest.show', $this->harvest->id);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (HarvestStockException $e) {
            report($e);
            $this->toastError($e->publicMessage);
        } catch (\Exception $e) {
            \Log::error('Error al actualizar cosecha', [
                'error' => $e->getMessage(),
                'user_id' => $user->id,
                'harvest_id' => $this->harvest->id,
                'trace' => $e->getTraceAsString(),
            ]);

            $this->toastError(__('Error al actualizar la cosecha. Por favor, intenta de nuevo.'));
        }
    }

    public function render()
    {
        $this->loadAvailableContainers();

        return view('livewire.viticulturist.digital-notebook.edit-harvest',
            $this->harvestFormRenderData(Auth::user())
        )->layout('layouts.app');
    }

    /**
     * Reloads the harvest and its activity (row-locked inside a transaction) and repeats the
     * edit checks, because the state captured in mount() may be stale when the write happens.
     */
    protected function reauthorizeForWrite(): bool
    {
        $user = Auth::user();

        $harvest = Harvest::whereHas('activity', fn ($q) => $q->where('viticulturist_id', $user->id))
            ->with([
                'activity' => fn ($q) => $q->lockForUpdate(),
                'activity.plot', 'activity.campaign', 'plotPlanting.grapeVariety',
            ])
            ->lockForUpdate()
            ->find($this->harvest?->getKey());

        abort_if($harvest === null, 403, __('No tienes permiso para editar esta actividad.'));

        if ($harvest->activity->isLocked()) {
            $this->toastError(__('No se puede editar una actividad bloqueada. Las actividades se bloquean automáticamente después de :days días para cumplimiento PAC.', ['days' => config('activities.lock_days', 7)]));
            $this->viticulturistRoleRedirect('harvests.index');

            return false;
        }

        abort_unless($user->can('update', $harvest->activity), 403, __('No tienes permiso para editar esta actividad.'));

        $this->harvest = $harvest;

        return true;
    }

    /**
     * Repeats, inside the write transaction and once the harvest and activity are locked, the checks
     * that validate() ran earlier. Plot and planting rows are locked so a concurrent reassignment
     * has to wait for this write instead of invalidating the check. The container baseline is the
     * harvest row just reloaded from the database, never client state.
     */
    protected function revalidateWriteTargets(User $user): bool
    {
        $plot = Plot::whereKey($this->plot_id)->lockForUpdate()->first();

        abort_unless(
            $plot !== null && $plot->viticulturist_id === $user->id && $user->can('update', $plot),
            403,
            __('No tienes permiso para crear actividades en esta parcela.')
        );

        if (! PlotPlanting::whereKey($this->plot_planting_id)->where('plot_id', $plot->id)->lockForUpdate()->exists()) {
            $this->addError('plot_planting_id', __('La plantación seleccionada no es válida.'));

            return false;
        }

        return $this->containerAssignmentIsValid($user);
    }

    protected function containerAssignmentIsValid(User $user): bool
    {
        if (! $this->container_id) {
            return true;
        }

        $container = Container::where('user_id', $user->id)->where('id', $this->container_id)->first();

        if (! $container) {
            $this->addError('container_id', __('El contenedor seleccionado no existe.'));

            return false;
        }

        if ($this->container_id != $this->harvest->container_id && ! $container->hasAvailableCapacity($required = $this->physicalQuantityToMove())) {
            $this->addError('container_id', __('Capacidad insuficiente. Disponible: :available kg, Necesario: :required kg.', [
                'available' => number_format($container->getAvailableCapacity(), 2),
                'required' => number_format($required, 2),
            ]));

            return false;
        }

        return true;
    }

    /**
     * Quantity the container service would move, derived from stored stock and not from client state;
     * only the proposed new weight comes from the form. The service re-checks with locks on write.
     */
    protected function physicalQuantityToMove(): float
    {
        return app(ContainerStockService::class)->physicalQuantityIfWeightBecomes($this->harvest, (float) $this->total_weight);
    }

    protected function loadAvailableContainers(): void
    {
        $query = Container::available()
            ->whereDoesntHave('harvests')
            ->where('user_id', auth()->id());

        if ($this->original_container_id) {
            $query->orWhere(function ($q) {
                $q->where('id', $this->original_container_id)->where('user_id', auth()->id());
            });
        }

        $this->availableContainers = $query->orderBy('created_at', 'desc')->get();
    }

    protected function rules(): array
    {
        return array_merge($this->harvestBaseRules(), [
            'destination_type' => 'nullable|in:winery,direct_sale,cooperative,self_consumption,other',
            'transport_document_number' => 'nullable|string|max:50',
            'destination_rega_code' => 'nullable|string|max:20',
            'crew_id' => $this->crewOwnershipRule(),
            'crew_member_id' => 'nullable|exists:users,id',
            'edit_notes' => 'nullable|string|min:10',
        ]);
    }
}
