<?php

namespace App\Notifications;

use App\Models\HarvestDelivery;
use App\Notifications\Concerns\BuildsMailInfoBox;
use App\Notifications\Concerns\RespectsPreferences;
use App\Support\AppLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class HarvestDeliveryAutoDisputedNotification extends Notification implements ShouldQueue
{
    use BuildsMailInfoBox, Queueable, RespectsPreferences;

    public function __construct(
        protected HarvestDelivery $delivery
    ) {}

    public function notificationCategory(): string
    {
        return 'harvest_delivery';
    }

    public function via(object $notifiable): array
    {
        return $this->filterChannelsByPreferences($notifiable, ['mail', 'database']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $delivery = $this->delivery;
        $planting = $delivery->plotPlanting;
        $harvest = $delivery->harvest;

        $variety = $planting?->grapeVariety->name ?? $planting->name ?? '—';
        $plot = $planting?->plot->name ?? '—';
        $winery = $harvest?->winery->name ?? '—';
        $discPct = $delivery->discrepancyPercentage();
        $showUrl = AppLink::url(
            route('viticulturist.harvests.show', [
                'planting' => $delivery->plot_planting_id,
                'vintage' => $delivery->vintage_year,
            ]),
            "agro365://harvests/{$delivery->plot_planting_id}/{$delivery->vintage_year}"
        );

        if (app()->environment('production')) {
            $showUrl = str_replace('http://', 'https://', $showUrl);
        }

        return (new MailMessage)
            ->subject(__('Diferencia en entrega — :variety · :year', ['variety' => $variety, 'year' => $delivery->vintage_year]))
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line(__('La bodega **:winery** ha registrado una recepción con una diferencia significativa respecto a tu declaración de entrega.', ['winery' => $winery]))
            ->line($this->infoBox([
                [__('Variedad'), $variety],
                [__('Parcela'), $plot],
                [__('Añada'), $delivery->vintage_year],
                [__('Kg declarados por ti'), format_kg((float) $delivery->delivered_kg)],
                [__('Kg registrados por la bodega'), $harvest ? format_kg((float) $harvest->total_weight) : null],
            ], 'amber', [__('Diferencia'), format_kg((float) $delivery->discrepancy_kg).($discPct ? ' ('.$discPct.'%)' : '')]))
            ->action(__('Ver detalle y reclamar'), $showUrl)
            ->line(__('Puedes revisar los datos y enviar una reclamación desde tu panel de vendimias si crees que hay un error.'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        $delivery = $this->delivery;
        $variety = $delivery->plotPlanting?->grapeVariety->name ?? $delivery->plotPlanting->name ?? '—';
        $winery = $delivery->harvest?->winery->name ?? '—';

        return [
            'type' => 'delivery_disputed',
            'icon' => 'exclamation-triangle',
            'color' => 'orange',
            'title' => __('Diferencia detectada en entrega'),
            'body' => __('La bodega :winery registró una diferencia de :kg en tu entrega de :variety (:year).', ['winery' => $winery, 'kg' => format_kg((float) $delivery->discrepancy_kg), 'variety' => $variety, 'year' => $delivery->vintage_year]),
            'link' => route('viticulturist.harvests.show', [
                'planting' => $delivery->plot_planting_id,
                'vintage' => $delivery->vintage_year,
            ]),
            'delivery_id' => $delivery->id,
        ];
    }
}
