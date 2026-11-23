<?php

namespace App\Livewire\Viticulturist\CampaignSign;

use App\Livewire\Concerns\WithFieldCampaignAuthorization;
use App\Livewire\Concerns\WithToastNotifications;
use App\Models\Ability;
use App\Models\Campaign;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Index extends Component
{
    use WithFieldCampaignAuthorization, WithToastNotifications;

    public ?Campaign $campaign = null;

    public $selectedCampaignId = null;

    public bool $confirmMid = false;

    public bool $confirmFinal = false;

    protected $queryString = [
        'selectedCampaignId' => ['except' => ''],
    ];

    public function mount()
    {
        $user = Auth::user();

        // Si viene por queryString, verificar ownership
        if ($this->selectedCampaignId) {
            $this->campaign = Campaign::forViticulturist($user->id)
                ->find($this->selectedCampaignId);
        }

        // Si no hay campaña válida, usar la activa
        if (! $this->campaign) {
            $this->campaign = Campaign::getOrCreateActiveForYear($user->id);
            $this->selectedCampaignId = $this->campaign?->id;
        }
    }

    public function updatedSelectedCampaignId(): void
    {
        $this->campaign = Campaign::forViticulturist(Auth::id())
            ->find($this->selectedCampaignId);

        $this->confirmMid = false;
        $this->confirmFinal = false;
        $this->resetValidation();
    }

    public function signMidValidation(): void
    {
        $this->sign($this->confirmMid, 'confirmMid', __('Debes confirmar la validación intermedia.'), function (Campaign $campaign): ?string {
            if ($campaign->mid_validation_signed) {
                return __('La validación intermedia ya está firmada.');
            }

            $campaign->update([
                'mid_validation_signed' => true,
                'mid_validation_date' => now(),
                'mid_validation_user_id' => Auth::id(),
            ]);

            return null;
        }, __('Validación intermedia firmada correctamente.'));
    }

    public function signFinalValidation(): void
    {
        $this->sign($this->confirmFinal, 'confirmFinal', __('Debes confirmar el cierre de campaña.'), function (Campaign $campaign): ?string {
            if ($campaign->final_validation_signed) {
                return __('El cierre de campaña ya está firmado.');
            }

            if (! $campaign->mid_validation_signed) {
                return __('Debes firmar la validación intermedia antes del cierre.');
            }

            $attributes = [
                'final_validation_signed' => true,
                'final_validation_date' => now(),
                'final_validation_user_id' => Auth::id(),
            ];

            // `locked_at` es la fecha del primer cierre: si la API ya cerró la campaña, la firma no la sobrescribe.
            if ($campaign->locked_at === null) {
                $attributes['locked_at'] = now();
            }

            $campaign->update($attributes);

            return null;
        }, __('Campaña cerrada y bloqueada correctamente.'));
    }

    public function render()
    {
        $campaigns = Campaign::forViticulturist(Auth::id())
            ->orderByDesc('year')
            ->get();

        return view('livewire.viticulturist.campaign-sign.index', [
            'campaigns' => $campaigns,
        ]);
    }

    /**
     * Las firmas se escriben sobre la fila releída y bloqueada, nunca sobre el modelo hidratado por Livewire: el estado
     * mostrado puede ser anterior a un cierre o a otra firma. Se vuelve a autorizar rol, plan y propietario porque ni
     * el middleware de la ruta ni mount() se ejecutan de nuevo en /livewire/update.
     *
     * @param callable(Campaign): ?string $signature escribe la firma y devuelve el motivo del rechazo, o null si firmó
     */
    private function sign(bool $confirmed, string $confirmField, string $confirmMessage, callable $signature, string $successMessage): void
    {
        if (! $this->readyToSign($confirmed, $confirmField, $confirmMessage)) {
            return;
        }

        try {
            $rejection = $this->withLockedCampaign('sign', $this->campaign->id, $signature);
        } catch (AuthorizationException|ModelNotFoundException) {
            $this->toastError(__('Campaña no válida.'));

            return;
        }

        $this->campaign->refresh();

        if ($rejection !== null) {
            $this->toastError($rejection);

            return;
        }

        $this->reset($confirmField);
        $this->toastSuccess($successMessage);
    }

    /**
     * Mismas barreras que la ruta: rol de campo (403) y capacidad `financial_stats` del plan (como require.ability).
     * Después, campaña seleccionada y confirmación del usuario.
     */
    private function readyToSign(bool $confirmed, string $confirmField, string $confirmMessage): bool
    {
        $this->authorizeFieldCampaignRole();

        if (! Auth::user()->hasPlanAbility(Ability::FINANCIAL_STATS)) {
            $this->toastError(__('Necesitas una suscripción activa para acceder a esta funcionalidad.'));

            return false;
        }

        if (! $this->campaign) {
            $this->toastError(__('Campaña no válida.'));

            return false;
        }

        if (! $confirmed) {
            $this->addError($confirmField, $confirmMessage);

            return false;
        }

        return true;
    }
}
