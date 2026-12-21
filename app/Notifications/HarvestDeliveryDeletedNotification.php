<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsMailInfoBox;
use App\Notifications\Concerns\RespectsPreferences;
use App\Support\AppLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class HarvestDeliveryDeletedNotification extends Notification implements ShouldQueue
{
    use BuildsMailInfoBox, Queueable, RespectsPreferences;

    public function __construct(
        protected string $viticulturistName,
        protected string $variety,
        protected string $plot,
        protected int $vintageYear,
        protected float $declaredKg,
        protected string $wineryReceptionUrl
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
        return (new MailMessage)
            ->subject(__('Declaración de entrega eliminada — :variety · :year', ['variety' => $this->variety, 'year' => $this->vintageYear]))
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line(__('El viticultor **:name** ha eliminado su declaración de entrega de uva. Tu recepción sigue registrada, pero ya no está vinculada a ninguna declaración.', ['name' => $this->viticulturistName]))
            ->line($this->infoBox([
                [__('Variedad'), $this->variety],
                [__('Parcela'), $this->plot],
                [__('Añada'), $this->vintageYear],
                [__('Kg que declaraba el viticultor'), format_kg($this->declaredKg)],
            ], 'red'))
            ->action(__('Ver recepciones'), AppLink::url($this->wineryReceptionUrl, 'agro365://home'))
            ->line(__('Tu recepción permanece activa. Puedes contactar con el viticultor si necesitas aclaración.'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'viticulturist_name' => $this->viticulturistName,
            'variety' => $this->variety,
            'plot' => $this->plot,
            'vintage_year' => $this->vintageYear,
            'declared_kg' => $this->declaredKg,
        ];
    }
}
