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

class HarvestDeliveryDisputedNotification extends Notification implements ShouldQueue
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
        $viticulturist = $delivery->viticulturist;
        $planting = $delivery->plotPlanting;
        $harvest = $delivery->harvest;

        $variety = $planting?->grapeVariety->name ?? $planting->name ?? '—';
        $plot = $planting?->plot->name ?? '—';
        $showUrl = AppLink::url(
            $harvest
                ? route('winery.grape-reception.show', $harvest->id)
                : route('winery.grape-reception.index'),
            'agro365://home'
        );

        if (app()->environment('production')) {
            $showUrl = str_replace('http://', 'https://', $showUrl);
        }

        return (new MailMessage)
            ->subject(__('Reclamación de entrega — :name · :variety', ['name' => $viticulturist->name ?? '—', 'variety' => $variety]))
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line(__('El viticultor **:name** ha enviado una reclamación sobre una diferencia en la entrega de uva.', ['name' => $viticulturist->name ?? '—']))
            ->line($this->infoBox([
                [__('Variedad'), $variety],
                [__('Parcela'), $plot],
                [__('Añada'), $delivery->vintage_year],
                [__('Kg declarados por el viticultor'), format_kg((float) $delivery->delivered_kg)],
                [__('Kg registrados por la bodega'), $harvest ? format_kg((float) $harvest->total_weight) : null],
            ], 'amber', [__('Diferencia'), format_kg((float) $delivery->discrepancy_kg).' ('.$delivery->discrepancyPercentage().'%)'], [__('Nota del viticultor'), $delivery->dispute_note]))
            ->action(__('Ver recepción'), $showUrl)
            ->line(__('Por favor, revisa los datos y contacta con el viticultor si es necesario.'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'delivery_id' => $this->delivery->id,
            'viticulturist_id' => $this->delivery->viticulturist_id,
            'harvest_id' => $this->delivery->harvest_id,
            'discrepancy_kg' => $this->delivery->discrepancy_kg,
        ];
    }
}
