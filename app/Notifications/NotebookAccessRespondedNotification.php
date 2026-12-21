<?php

namespace App\Notifications;

use App\Models\NotebookAccessRequest;
use App\Models\User;
use App\Notifications\Concerns\RespectsPreferences;
use App\Support\AppLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NotebookAccessRespondedNotification extends Notification implements ShouldQueue
{
    use Queueable, RespectsPreferences;

    public function __construct(
        protected User $viticulturist,
        protected string $status, // approved | rejected
    ) {}

    public function notificationCategory(): string
    {
        return 'notebook_access';
    }

    public function via(object $notifiable): array
    {
        return $this->filterChannelsByPreferences($notifiable, ['mail', 'database']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = AppLink::url(route('winery.viticulturists.index'), 'agro365://home');

        if (app()->environment('production')) {
            $url = str_replace('http://', 'https://', $url);
        }

        $approved = $this->status === NotebookAccessRequest::STATUS_APPROVED;

        $name = $this->viticulturist->name;
        $subject = $approved
            ? __('Acceso al cuaderno aprobado — :name', ['name' => $name])
            : __('Solicitud de acceso al cuaderno rechazada — :name', ['name' => $name]);
        $body = $approved
            ? __('El viticultor **:name** ha aprobado tu solicitud. Ya puedes consultar su cuaderno de campo digital.', ['name' => $name])
            : __('El viticultor **:name** ha rechazado tu solicitud de acceso al cuaderno de campo.', ['name' => $name]);

        return (new MailMessage)
            ->subject($subject)
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line($body)
            ->action(__('Ir a mis viticultores'), $url)
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'viticulturist_id' => $this->viticulturist->id,
            'viticulturist_name' => $this->viticulturist->name,
            'status' => $this->status,
        ];
    }
}
