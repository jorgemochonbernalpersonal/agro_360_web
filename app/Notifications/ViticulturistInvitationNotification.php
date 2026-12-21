<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\AppLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ViticulturistInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected User $creator,
        protected string $token,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $webUrl = route('auth.claim-account', ['token' => $this->token]);
        $deepUrl = 'agro365://claim/'.$this->token;

        if (app()->environment('production')) {
            $webUrl = str_replace('http://', 'https://', $webUrl);
        }

        return (new MailMessage)
            ->subject(__('Invitación a Agro365'))
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']))
            ->line($this->invitationLine())
            ->line(__('Ya tienes tus parcelas y plantaciones configuradas. Solo necesitas activar tu cuenta para acceder al cuaderno de campo digital.'))
            ->line(__('Usa el siguiente enlace para activar tu cuenta y elegir tu contraseña:'))
            ->action(__('Activar mi cuenta'), AppLink::url($webUrl, $deepUrl))
            ->line(__('---'))
            ->line(__('**Para volver a entrar después:** ve a agro365.es, haz clic en "Iniciar sesión" y usa tu email con la contraseña que elijas ahora. Si no la recuerdas, usa "¿Olvidaste tu contraseña?".'))
            ->line(__('Si no esperabas esta invitación, puedes ignorar este correo.'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }

    private function invitationLine(): string
    {
        $name = $this->creator->name;

        return $this->creator->isSupervisor()
            ? __('La denominación de origen **:name** te ha invitado a acceder a Agro365.', ['name' => $name])
            : __('La bodega **:name** te ha invitado a acceder a Agro365.', ['name' => $name]);
    }
}
