<?php

namespace App\Livewire\Admin\Scheduler;

use App\Livewire\Concerns\WithReadOnlyGuard;
use App\Livewire\Concerns\WithToastNotifications;
use App\Services\SecurityLogger;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

class Index extends Component
{
    use WithReadOnlyGuard, WithToastNotifications;

    // Tasks defined in routes/console.php
    private const TASKS = [
        ['command' => 'queue:work',                        'schedule' => 'Cada minuto',       'desc' => 'Procesa jobs de la cola (remote-sensing + default)',        'icon' => 'queue-list',          'color' => 'blue'],
        ['command' => 'users:delete-unverified',           'schedule' => 'Diario 03:00',      'desc' => 'Elimina usuarios sin verificar en más de 24h',              'icon' => 'user-minus',          'color' => 'red'],
        ['command' => 'logs:cleanup',                      'schedule' => 'Diario 02:00',      'desc' => 'Limpia logs antiguos del sistema',                          'icon' => 'trash',               'color' => 'zinc'],
        ['command' => 'remote-sensing:update-all',         'schedule' => 'Diario 02:00',      'desc' => 'Actualiza NDVI de todas las parcelas',                      'icon' => 'globe-alt',           'color' => 'agro'],
        ['command' => 'remote-sensing:update-enriched',    'schedule' => 'Diario 02:30',      'desc' => 'Actualiza GNDVI, LAI, SMAP, ET (datos enriquecidos)',        'icon' => 'signal',              'color' => 'agro'],
        ['command' => 'remote-sensing:clean-old-data',     'schedule' => 'Lunes 03:00',       'desc' => 'Elimina datos de teledetección con más de 365 días',        'icon' => 'archive-box-x-mark',  'color' => 'orange'],
        ['command' => 'containers:check-maintenance',      'schedule' => 'Diario 08:00',      'desc' => 'Alertas de mantenimiento de depósitos (próximos 7 días)',   'icon' => 'beaker',              'color' => 'purple'],
        ['command' => 'viticulturists:clean-stale-invitations', 'schedule' => 'Lunes 04:00', 'desc' => 'Limpia invitaciones de viticultores caducadas (>30 días)',   'icon' => 'envelope-open',       'color' => 'zinc'],
        ['command' => 'agro:regulatory-reminders',         'schedule' => 'Diario 08:30',      'desc' => 'Recordatorios de plazos INFOVI (7 días y 1 día antes)',     'icon' => 'bell-alert',          'color' => 'yellow'],
        ['command' => 'agro:notebook-access-reminders',    'schedule' => 'Lunes 09:00',       'desc' => 'Recordatorios de solicitudes de cuaderno sin respuesta',    'icon' => 'book-open',           'color' => 'blue'],
        ['command' => 'alerts:check',                      'schedule' => 'Diario 09:00',      'desc' => 'Alertas de NDVI bajo umbral configurado',                   'icon' => 'exclamation-triangle', 'color' => 'red'],
        ['command' => 'treatments:send-withdrawal-alerts', 'schedule' => 'Diario 08:15',      'desc' => 'Alertas de plazo de seguridad fitosanitario',               'icon' => 'shield-check',        'color' => 'green'],
        ['command' => 'notifications:send-digest',         'schedule' => 'Diario 08:00',      'desc' => 'Digest diario de notificaciones (modo digest)',             'icon' => 'inbox',               'color' => 'blue'],
        ['command' => 'supervisor-requests:due-reminders', 'schedule' => 'Diario 09:00',      'desc' => 'Avisos de vencimiento de solicitudes DO',                   'icon' => 'clock',               'color' => 'purple'],
    ];

    public function runNow(string $command): void
    {
        if ($this->isReadOnly()) {
            return;
        }

        // Whitelist server-side: solo comandos definidos en TASKS pueden lanzarse
        // bajo demanda. Sin esto, runNow ejecutaría cualquier comando Artisan
        // recibido del cliente. queue:work se excluye porque es de larga duración
        // y colgaría el request HTTP.
        $allowed = array_diff(array_column(self::TASKS, 'command'), ['queue:work']);
        if (! in_array($command, $allowed, true)) {
            $this->toastError(__('Comando no permitido.'));

            return;
        }

        try {
            $exitCode = Artisan::call($command);

            if ($exitCode !== 0) {
                $this->auditRun($command, 'failed');
                $this->dispatch('toast', message: __('El comando terminó con errores (código :code).', ['code' => $exitCode]), type: 'error');

                return;
            }

            Cache::put("scheduler.last_run.{$command}", now()->timestamp, now()->addDays(7));
            $this->auditRun($command, 'ok');
            $this->dispatch('toast', message: 'Comando ejecutado.', type: 'success');
        } catch (\Throwable $e) {
            $this->auditRun($command, 'failed');
            $this->dispatch('toast', message: __('Error: :message', ['message' => $e->getMessage()]), type: 'error');
        }
    }

    public function render()
    {
        $tasks = collect(self::TASKS)->map(function ($task) {
            $cacheKey = "scheduler.last_run.{$task['command']}";
            $lastRun = Cache::get($cacheKey);
            $task['last_run'] = $lastRun
                ? \Carbon\Carbon::createFromTimestamp($lastRun)->diffForHumans()
                : null;

            return $task;
        });

        $failedCount = 0;
        try {
            $failedCount = \Illuminate\Support\Facades\DB::table('failed_jobs')->count();
        } catch (\Throwable) {
        }

        return view('livewire.admin.scheduler.index', compact('tasks', 'failedCount'))
            ->layout('layouts.app', [
                'title' => 'Scheduler - Admin - Agro365',
                'description' => 'Monitor de tareas programadas del sistema',
            ]);
    }

    private function auditRun(string $command, string $result): void
    {
        SecurityLogger::logSecurityEvent('scheduler_command_run', [
            'admin_id' => Auth::id(),
            'command' => $command,
            'result' => $result,
        ]);
    }
}
