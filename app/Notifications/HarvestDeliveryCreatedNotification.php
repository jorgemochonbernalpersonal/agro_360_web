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

class HarvestDeliveryCreatedNotification extends Notification implements ShouldQueue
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
        $viticulturist = $delivery->viticulturist;

        $variety = $planting?->grapeVariety->name ?? $planting->name ?? '—';
        $plot = $planting?->plot->name ?? '—';
        $showUrl = AppLink::url(route('winery.grape-reception.index'), 'agro365://home');

        if (app()->environment('production')) {
            $showUrl = str_replace('http://', 'https://', $showUrl);
        }

        return (new MailMessage)
            ->subject(__('Nueva entrega declarada — :variety · :year', ['variety' => $variety, 'year' => $delivery->vintage_year]))
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line(__('El viticultor **:name** ha registrado una nueva entrega de uva.', ['name' => $viticulturist->name ?? '—']))
            ->line($this->infoBox([
                [__('Viticultor'), $viticulturist->name ?? null],
                [__('Variedad'), $variety],
                [__('Parcela'), $plot],
                [__('Añada'), $delivery->vintage_year],
                [__('Kg declarados'), format_kg((float) $delivery->delivered_kg)],
                [__('Fecha de entrega'), $delivery->delivery_date->format('d/m/Y')],
                ...($delivery->ticket_number ? [[__('Albarán'), $delivery->ticket_number]] : []),
            ], 'blue'))
            ->action(__('Ir a recepciones de bodega'), $showUrl)
            ->line(__('Registra la recepción en tu panel para confirmar o gestionar la diferencia de peso.'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'delivery_id' => $this->delivery->id,
            'viticulturist_id' => $this->delivery->viticulturist_id,
            'delivered_kg' => $this->delivery->delivered_kg,
            'vintage_year' => $this->delivery->vintage_year,
        ];
    }
}
