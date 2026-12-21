<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;

class VerifyEmailNotification extends VerifyEmail
{
    public function toMail($notifiable)
    {
        $verificationUrl = $this->verificationUrl($notifiable);

        $isWinery = $notifiable->hasWineryAccess();

        $introduction = $isWinery
            ? __('Gracias por registrarte en Agro365 como **bodega**, tu plataforma de gestión de vendimia, viticultores y bodega digital.')
            : __('Gracias por registrarte en Agro365 como **viticultor**, tu cuaderno de campo digital para viticultores.');

        $features = $isWinery
            ? [
                '✅ '.__('Gestionar campañas de vendimia y recepciones de uva'),
                '✅ '.__('Administrar tus viticultores asociados'),
                '✅ '.__('Consultar parcelas y datos SIGPAC de tus viticultores'),
                '✅ '.__('Teledetección y mapa de viñedos asociados'),
                '✅ '.__('Control de lotes de vino y contenedores'),
                '✅ '.__('Facturación de compra de uva y venta de vino'),
                '✅ '.__('Acceso al cuaderno de campo de tus viticultores'),
            ]
            : [
                '✅ '.__('Gestionar tus parcelas y plantaciones'),
                '✅ '.__('Registrar actividades agrícolas (fitosanitarios, riegos, cosechas...)'),
                '✅ '.__('Generar informes oficiales con firma digital'),
                '✅ '.__('Monitorear la salud de tus viñedos con teledetección'),
                '✅ '.__('Controlar el stock de productos y maquinaria'),
            ];

        $message = (new MailMessage)
            ->subject(__('Verifica tu email — Agro365'))
            ->greeting(__('Hola :name,', ['name' => $notifiable->name]))
            ->line($introduction)
            ->line(__('Para completar tu registro, verifica tu dirección de correo electrónico haciendo clic en el siguiente botón:'))
            ->action(__('Verificar mi email'), $verificationUrl)
            ->line(__('Este enlace de verificación expirará en 24 horas.'))
            ->line(__('**¿Qué puedes hacer en Agro365?**'));

        foreach ($features as $feature) {
            $message->line($feature);
        }

        return $message
            ->line(__('---'))
            ->line(__('**Para volver a entrar en Agro365:** ve a agro365.es, haz clic en "Iniciar sesión" y usa este email con la contraseña que elegiste al registrarte. Si no la recuerdas, usa la opción "¿Olvidaste tu contraseña?".'))
            ->line(__('Si no has solicitado esta cuenta, puedes ignorar este mensaje sin problemas.'))
            ->line(__('Si tienes alguna pregunta, puedes contactarnos en info@agro365.es'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }
}
