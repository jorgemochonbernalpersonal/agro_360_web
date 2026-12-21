<?php

namespace App\Notifications;

use App\Notifications\Concerns\RespectsPreferences;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class RegulatoryDeadlineNotification extends Notification implements ShouldQueue
{
    use Queueable, RespectsPreferences;

    public function __construct(
        public readonly string $deadlineLabel,
        public readonly string $deadlineDate,
        public readonly int $daysLeft,
        public readonly string $producerType,  // 'gran' | 'pequeño'
        public readonly string $deadlineType,  // 'monthly' | 'semi_annual'
    ) {}

    public function notificationCategory(): string
    {
        return 'regulatory';
    }

    public function via(object $notifiable): array
    {
        return $this->filterChannelsByPreferences($notifiable, ['mail', 'database']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $prefix = $this->daysLeft === 1 ? '⚠️ '.__('URGENTE').' — ' : '';
        $date = Carbon::parse($this->deadlineDate)->isoFormat('LL');
        $producer = $this->producerType === 'gran' ? __('Gran productor') : __('Pequeño productor');
        $declaration = $this->deadlineType === 'monthly' ? __('declaración mensual') : __('declaración semestral');

        return (new MailMessage)
            ->subject($prefix.trans_choice('INFOVI — Declaración vence en :count día|INFOVI — Declaración vence en :count días', $this->daysLeft))
            ->greeting(__('Hola :name,', ['name' => $notifiable->name]))
            ->line(__('Tu próxima declaración **INFOVI** está a punto de vencer.'))
            ->line('**'.__('Declaración').':** '.$this->deadlineLabel)
            ->line('**'.__('Fecha límite').':** '.$date)
            ->line('**'.__('Tipo de productor').':** '.$producer.' ('.$declaration.')')
            ->line('---')
            ->line(__('**Pasos para declarar:**'))
            ->line(implode("\n", [
                '1. '.__('Abre Agro365 → SILICIE → INFOVI y comprueba los cuadros de existencias.'),
                '2. '.__('Exporta el CSV SILICIE desde el panel SILICIE.'),
                '3. '.__('Accede a **mapa.gob.es/infovi** y envía la declaración.'),
            ]))
            ->action(__('Abrir INFOVI en Agro365'), route('winery.silicie.infovi'))
            ->line(__('Si ya has realizado la declaración puedes ignorar este recordatorio.'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'regulatory_deadline',
            'deadline_label' => $this->deadlineLabel,
            'deadline_date' => $this->deadlineDate,
            'days_left' => $this->daysLeft,
            'producer_type' => $this->producerType,
            'deadline_type' => $this->deadlineType,
        ];
    }
}
