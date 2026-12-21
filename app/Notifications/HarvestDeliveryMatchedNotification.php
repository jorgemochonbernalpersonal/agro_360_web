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

class HarvestDeliveryMatchedNotification extends Notification implements ShouldQueue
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
            ->subject(__('Entrega confirmada — :variety · :year', ['variety' => $variety, 'year' => $delivery->vintage_year]))
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line(__('La bodega **:winery** ha confirmado la recepción de tu entrega de uva. Las cantidades coinciden.', ['winery' => $winery]))
            ->line($this->infoBox([
                [__('Variedad'), $variety],
                [__('Parcela'), $plot],
                [__('Añada'), $delivery->vintage_year],
                [__('Kg declarados'), format_kg((float) $delivery->delivered_kg)],
                [__('Kg recibidos por la bodega'), $harvest ? format_kg((float) $harvest->total_weight) : null],
            ], 'green', ['✓ '.__('Cantidades confirmadas sin diferencia significativa')]))
            ->action(__('Ver detalle de cosecha'), $showUrl)
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        $delivery = $this->delivery;
        $variety = $delivery->plotPlanting?->grapeVariety->name ?? $delivery->plotPlanting->name ?? '—';
        $winery = $delivery->harvest?->winery->name ?? '—';

        return [
            'type' => 'delivery_matched',
            'icon' => 'check-circle',
            'color' => 'green',
            'title' => __('Entrega confirmada por la bodega'),
            'body' => __('La bodega :winery ha confirmado tu entrega de :variety (:year).', ['winery' => $winery, 'variety' => $variety, 'year' => $delivery->vintage_year]),
            'link' => route('viticulturist.harvests.show', [
                'planting' => $delivery->plot_planting_id,
                'vintage' => $delivery->vintage_year,
            ]),
            'delivery_id' => $delivery->id,
        ];
    }
}
