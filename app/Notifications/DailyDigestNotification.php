<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

class DailyDigestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Collection $unreadNotifications
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = $this->unreadNotifications->count();

        $mail = (new MailMessage)
            ->subject(__('Resumen diario Agro365 — :count notificaciones', ['count' => $count]))
            ->greeting(__('Buenos días, :name', ['name' => $notifiable->name]))
            ->line(__('Tienes **:count notificaciones** pendientes de revisar:', ['count' => $count]));

        foreach ($this->unreadNotifications->take(10) as $notification) {
            $data = $notification->data;
            $message = $data['message'] ?? $data['title'] ?? __('Nueva notificación');
            $icon = $data['icon'] ?? $data['report_icon'] ?? '•';
            $mail->line("{$icon} {$message}");
        }

        if ($count > 10) {
            $remaining = $count - 10;
            $mail->line(__('...y :remaining más.', ['remaining' => $remaining]));
        }

        $mail->action(__('Ver todas en Agro365'), route('dashboard'))
            ->line(__('Puedes cambiar a notificaciones instantáneas en Configuración > Notificaciones.'));

        return $mail;
    }
}
