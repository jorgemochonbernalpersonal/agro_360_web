<?php

namespace App\Notifications;

use App\Models\SupportTicket;
use App\Notifications\Concerns\BuildsMailInfoBox;
use App\Notifications\Concerns\RespectsPreferences;
use App\Support\AppLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SupportTicketCreatedNotification extends Notification implements ShouldQueue
{
    use BuildsMailInfoBox, Queueable, RespectsPreferences;

    public function __construct(
        protected SupportTicket $ticket
    ) {}

    /**
     * Get the notification's delivery channels.
     */
    public function notificationCategory(): string
    {
        return 'support';
    }

    public function via(object $notifiable): array
    {
        return $this->filterChannelsByPreferences($notifiable, ['mail', 'database']);
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $ticketUrl = AppLink::url(route('viticulturist.support.index'), 'agro365://home');

        if (app()->environment('production')) {
            $ticketUrl = str_replace('http://', 'https://', $ticketUrl);
        }

        $typeLabels = [
            'bug' => '🐛 '.__('Error'),
            'feature' => '✨ '.__('Nueva funcionalidad'),
            'improvement' => '🚀 '.__('Mejora'),
            'question' => '❓ '.__('Pregunta'),
        ];

        $priorityLabels = [
            'low' => '⚪ '.__('Baja'),
            'medium' => '🟡 '.__('Media'),
            'high' => '🟠 '.__('Alta'),
            'urgent' => '🔴 '.__('Urgente'),
        ];

        $typeLabel = $typeLabels[$this->ticket->type];
        $priorityLabel = $priorityLabels[$this->ticket->priority];

        return (new MailMessage)
            ->subject(__('Nuevo ticket de soporte — :title', ['title' => $this->ticket->title]))
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line(__('Se ha creado un nuevo ticket de soporte en Agro365.'))
            ->line($this->infoBox(
                [
                    [__('Usuario'), $this->ticket->user->name.' ('.$this->ticket->user->email.')'],
                    [__('Título'), $this->ticket->title],
                    [__('Tipo'), $typeLabel],
                    [__('Prioridad'), $priorityLabel],
                ],
                note: [__('Descripción'), $this->ticket->description],
                link: $this->ticket->image ? [__('Ver imagen'), url($this->ticket->image_url)] : null,
            ))
            ->action(__('Ver Ticket'), $ticketUrl)
            ->line(__('Por favor, revisa el ticket y responde al usuario lo antes posible.'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'ticket_id' => $this->ticket->id,
            'title' => $this->ticket->title,
            'user_name' => $this->ticket->user->name,
            'type' => $this->ticket->type,
            'priority' => $this->ticket->priority,
        ];
    }
}
