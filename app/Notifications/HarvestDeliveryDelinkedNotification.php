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

class HarvestDeliveryDelinkedNotification extends Notification implements ShouldQueue
{
    use BuildsMailInfoBox, Queueable, RespectsPreferences;

    public function __construct(
        protected HarvestDelivery $delivery,
        protected float $oldKg,
        protected float $newKg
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
            ->subject(__('Entrega modificada por el viticultor — :variety · :year', ['variety' => $variety, 'year' => $delivery->vintage_year]))
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line(__('El viticultor **:name** ha modificado los kg declarados en una entrega que ya estaba confirmada. La confirmación ha quedado **desvinculada** y la entrega vuelve a estado pendiente.', ['name' => $viticulturist->name ?? '—']))
            ->line($this->infoBox([
                [__('Variedad'), $variety],
                [__('Parcela'), $plot],
                [__('Añada'), $delivery->vintage_year],
                [__('Kg anteriores'), format_kg($this->oldKg)],
                [__('Kg nuevos declarados'), format_kg($this->newKg)],
            ], 'amber'))
            ->action(__('Ver recepciones'), $showUrl)
            ->line(__('Tu recepción sigue registrada. La declaración del viticultor queda pendiente de re-vinculación.'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'delivery_id' => $this->delivery->id,
            'viticulturist_id' => $this->delivery->viticulturist_id,
            'old_kg' => $this->oldKg,
            'new_kg' => $this->newKg,
        ];
    }
}
