<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsMailInfoBox;
use App\Notifications\Concerns\RespectsPreferences;
use App\Support\AppLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

class ContainerMaintenanceAlertNotification extends Notification implements ShouldQueue
{
    use BuildsMailInfoBox, Queueable, RespectsPreferences;

    /**
     * @param Collection $overdue  Mantenimientos vencidos (scheduled_date < hoy, status = scheduled)
     * @param Collection $upcoming Mantenimientos próximos (next_maintenance_date en los próximos 7 días)
     */
    public function __construct(
        protected Collection $overdue,
        protected Collection $upcoming,
    ) {}

    public function notificationCategory(): string
    {
        return 'container_maintenance';
    }

    public function via(object $notifiable): array
    {
        return $this->filterChannelsByPreferences($notifiable, ['mail', 'database']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $overdueCount = $this->overdue->count();
        $upcomingCount = $this->upcoming->count();
        $total = $overdueCount + $upcomingCount;

        $subject = $total === 1
            ? __('Aviso de mantenimiento de contenedor')
            : __(':count avisos de mantenimiento de contenedores', ['count' => $total]);

        $url = AppLink::url(route('winery.containers.index'), 'agro365://containers');
        if (app()->environment('production')) {
            $url = str_replace('http://', 'https://', $url);
        }

        $mail = (new MailMessage)
            ->subject($subject)
            ->greeting(__('Hola :name', ['name' => $notifiable->name ?: '']));

        if ($overdueCount > 0) {
            $mail->line($this->dataTable(
                [__('Contenedor'), __('Tipo'), __('Fecha prevista')],
                $this->overdue->map(fn ($maintenance) => [
                    $maintenance->container->name,
                    $maintenance->getTypeLabel(),
                    $maintenance->scheduled_date?->format('d/m/Y'),
                ])->values()->all(),
                'red',
                '⚠️ '.trans_choice(':count mantenimiento vencido|:count mantenimientos vencidos', $overdueCount),
            ));
        }

        if ($upcomingCount > 0) {
            $mail->line($this->dataTable(
                [__('Contenedor'), __('Próximo mantenimiento')],
                $this->upcoming->map(fn ($container) => [
                    $container->name,
                    $container->next_maintenance_date?->format('d/m/Y'),
                ])->values()->all(),
                'amber',
                '🔔 '.trans_choice(':count contenedor con mantenimiento próximo (próximos 7 días)|:count contenedores con mantenimiento próximo (próximos 7 días)', $upcomingCount),
            ));
        }

        return $mail
            ->action(__('Ver mis contenedores'), $url)
            ->line(__('Accede a tu panel de bodega para gestionar los mantenimientos.'))
            ->salutation(__('Saludos, El equipo de Agro365'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'overdue_count' => $this->overdue->count(),
            'upcoming_count' => $this->upcoming->count(),
        ];
    }
}
