<?php

namespace App\Notifications;

use App\Models\Ability;
use App\Notifications\Concerns\RespectsPreferences;
use App\Support\AppLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notifica a la BODEGA cuando el supervisor activa o desactiva un módulo.
 */
class WineryAbilityChangedNotification extends Notification implements ShouldQueue
{
    use Queueable, RespectsPreferences;

    public function __construct(
        protected Ability $ability,
        protected bool $granted,       // true = activado, false = desactivado
        protected string $supervisorName
    ) {}

    public function notificationCategory(): string
    {
        return 'do_requests';
    }

    public function via(object $notifiable): array
    {
        return $this->filterChannelsByPreferences($notifiable, ['mail', 'database']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = AppLink::url(route('winery.denomination.index'), 'agro365://home');

        if (app()->environment('production')) {
            $url = str_replace('http://', 'https://', $url);
        }

        $module = $this->ability->name;
        $subject = $this->granted
            ? __('✅ Módulo activado por tu DO — :module', ['module' => $module])
            : __('⚠️ Módulo desactivado por tu DO — :module', ['module' => $module]);

        return (new MailMessage)
            ->subject($subject)
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line(
                $this->granted
                    ? __('Tu Denominación de Origen **:name** ha **activado** el módulo **:module** en tu cuenta.', ['name' => $this->supervisorName, 'module' => $module])
                    : __('Tu Denominación de Origen **:name** ha **desactivado** el módulo **:module** en tu cuenta.', ['name' => $this->supervisorName, 'module' => $module])
            )
            ->when(
                $this->granted,
                fn ($m) => $m->line(__('Ya puedes acceder a este módulo desde tu panel.')),
                fn ($m) => $m->line(__('Si tienes dudas sobre este cambio, contacta con tu denominación de origen.'))
            )
            ->action(__('Ver mi DO'), $url)
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'ability_id' => $this->ability->id,
            'ability_name' => $this->ability->name,
            'ability_code' => $this->ability->code,
            'granted' => $this->granted,
            'supervisor_name' => $this->supervisorName,
            'icon' => $this->granted ? '🔓' : '🔒',
            'message' => ($this->granted ? 'Módulo activado' : 'Módulo desactivado').': '.$this->ability->name,
            'action_url' => route('winery.denomination.index'),
            'action_text' => __('Ver mi DO'),
        ];
    }
}
