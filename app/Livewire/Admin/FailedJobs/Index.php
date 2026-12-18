<?php

namespace App\Livewire\Admin\FailedJobs;

use App\Livewire\Concerns\WithReadOnlyGuard;
use App\Livewire\Concerns\WithToastNotifications;
use App\Services\SecurityLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination, WithReadOnlyGuard, WithToastNotifications;

    private const AUDIT_ID_LIMIT = 100;

    private const AUDIT_GROUP_LIMIT = 50;

    public string $search = '';

    protected $queryString = [
        'search' => ['except' => ''],
    ];

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function retryJob(int $id): void
    {
        if ($this->isReadOnly()) {
            return;
        }

        try {
            ['moved' => $moved, 'skipped' => $skipped] = $this->requeue($id);
        } catch (\Throwable $e) {
            report($e);
            $this->toastError(__('Error al reintentar el job.'));

            return;
        }

        if ($moved->isEmpty()) {
            $this->toastError($skipped->isEmpty()
                ? __('Job no encontrado.')
                : __('Este job usa una conexión de cola que no se puede reencolar desde Admin. No se ha movido.'));

            return;
        }

        SecurityLogger::logSecurityEvent('failed_job_retried', [
            'admin_id' => Auth::id(),
            'job_id' => $id,
            'queue' => $moved->first()->queue,
            'job' => $this->jobName($moved->first()),
        ]);

        $this->toastSuccess(__('Job reencolado correctamente.'));
    }

    public function deleteJob(int $id): void
    {
        if ($this->isReadOnly()) {
            return;
        }

        $job = DB::transaction(function () use ($id) {
            $job = DB::table('failed_jobs')->where('id', $id)->lockForUpdate()->first(['id', 'queue', 'payload']);

            if ($job) {
                DB::table('failed_jobs')->where('id', $id)->delete();
            }

            return $job;
        });

        if (! $job) {
            $this->toastError(__('Job no encontrado.'));

            return;
        }

        SecurityLogger::logSecurityEvent('failed_job_deleted', [
            'admin_id' => Auth::id(),
            'job_id' => $id,
            'queue' => $job->queue,
            'job' => $this->jobName($job),
        ]);

        $this->toastSuccess(__('Job eliminado.'));
    }

    public function retryAll(): void
    {
        if ($this->isReadOnly()) {
            return;
        }

        try {
            ['moved' => $moved, 'skipped' => $skipped] = $this->requeue();
        } catch (\Throwable $e) {
            report($e);
            $this->toastError(__('Error al reintentar los jobs. No se ha movido ninguno.'));

            return;
        }

        if ($moved->isEmpty() && $skipped->isEmpty()) {
            $this->toastError(__('No hay jobs fallidos que reintentar.'));

            return;
        }

        if ($moved->isEmpty()) {
            $this->toastError(__('Ningún job usa una conexión de cola que se pueda reencolar desde Admin.'));

            return;
        }

        SecurityLogger::logSecurityEvent('failed_jobs_retry_all', [
            'admin_id' => Auth::id(),
            ...$this->auditContext($moved),
            'skipped' => $skipped->count(),
            'skipped_ids' => $skipped->pluck('id')->take(self::AUDIT_ID_LIMIT)->values()->all(),
        ]);

        $message = "{$moved->count()} job(s) reencolados.";
        if ($skipped->isNotEmpty()) {
            $message .= " {$skipped->count()} no se han movido por usar otra conexión de cola.";
        }

        $this->toastSuccess($message);
    }

    public function deleteAll(): void
    {
        if ($this->isReadOnly()) {
            return;
        }

        $jobs = DB::transaction(function () {
            $jobs = DB::table('failed_jobs')->lockForUpdate()->get(['id', 'queue', 'payload']);

            foreach ($jobs->chunk(500) as $chunk) {
                DB::table('failed_jobs')->whereIn('id', $chunk->pluck('id')->all())->delete();
            }

            return $jobs;
        });

        if ($jobs->isEmpty()) {
            $this->toastError(__('No hay jobs fallidos.'));

            return;
        }

        SecurityLogger::logSecurityEvent('failed_jobs_flush', [
            'admin_id' => Auth::id(),
            ...$this->auditContext($jobs),
        ]);

        $this->toastSuccess("{$jobs->count()} job(s) eliminados permanentemente.");
    }

    public function render()
    {
        $query = DB::table('failed_jobs')->orderByDesc('failed_at');

        if ($this->search) {
            $s = '%'.$this->search.'%';
            $query->where(function ($q) use ($s) {
                $q->where('queue', 'like', $s)
                    ->orWhere('payload', 'like', $s)
                    ->orWhere('exception', 'like', $s);
            });
        }

        $jobs = $query->paginate(20);
        $totalCount = DB::table('failed_jobs')->count();

        return view('livewire.admin.failed-jobs.index', compact('jobs', 'totalCount'))
            ->layout('layouts.app', [
                'title' => __('Jobs Fallidos - Admin - Agro365'),
                'description' => __('Monitor y gestión de jobs fallidos de la cola de trabajos'),
            ]);
    }

    /**
     * @return array{moved: Collection, skipped: Collection}
     */
    private function requeue(?int $id = null): array
    {
        return DB::transaction(function () use ($id) {
            $jobs = DB::table('failed_jobs')
                ->when($id !== null, fn ($q) => $q->where('id', $id))
                ->lockForUpdate()
                ->get(['id', 'connection', 'queue', 'payload']);

            [$moved, $skipped] = $jobs->partition(fn ($job) => $this->queueTable($job->connection) !== null);

            foreach ($moved->groupBy(fn ($job) => $this->queueTable($job->connection)) as $table => $group) {
                foreach ($group->chunk(500) as $chunk) {
                    DB::table('failed_jobs')->whereIn('id', $chunk->pluck('id')->all())->delete();
                    DB::table($table)->insert($chunk->map(fn ($j) => [
                        'queue' => $j->queue,
                        'payload' => $j->payload,
                        'attempts' => 0,
                        'reserved_at' => null,
                        'available_at' => now()->timestamp,
                        'created_at' => now()->timestamp,
                    ])->all());
                }
            }

            return ['moved' => $moved->values(), 'skipped' => $skipped->values()];
        });
    }

    private function queueTable(?string $connection): ?string
    {
        $config = $connection === null ? null : config("queue.connections.{$connection}");

        if (! is_array($config) || ($config['driver'] ?? null) !== 'database') {
            return null;
        }

        if (($config['connection'] ?? null) !== null && $config['connection'] !== config('database.default')) {
            return null;
        }

        return $config['table'] ?? 'jobs';
    }

    private function jobName(object $job): string
    {
        $payload = json_decode($job->payload, true);

        return is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : 'desconocido';
    }

    private function auditContext(Collection $jobs): array
    {
        return [
            'count' => $jobs->count(),
            'job_ids' => $jobs->pluck('id')->take(self::AUDIT_ID_LIMIT)->values()->all(),
            'ids_truncated' => $jobs->count() > self::AUDIT_ID_LIMIT,
            'by_queue' => $jobs->countBy(fn ($job) => Str::limit((string) $job->queue, 60, ''))->take(self::AUDIT_GROUP_LIMIT)->all(),
            'by_job' => $jobs->countBy(fn ($job) => Str::limit($this->jobName($job), 120, ''))->take(self::AUDIT_GROUP_LIMIT)->all(),
        ];
    }
}
