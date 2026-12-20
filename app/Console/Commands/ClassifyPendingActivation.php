<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\WineryViticulturist;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ClassifyPendingActivation extends Command
{
    private const UNTOUCHED_COLUMNS = [
        'deactivated_at',
        'activation_pending_at',
        'activated_at',
        'last_login_at',
        'email_verified_at',
        'google_id',
        'apple_id',
    ];

    private const ADMIN_ACCESS_EVENTS = [
        'admin_user_activated',
        'admin_user_approved',
        'admin_user_deactivated',
        'user_account_toggled',
        'user_approved_by_admin',
        'users_bulk_activated',
        'users_bulk_deactivated',
    ];

    protected $signature = 'accounts:classify-pending-activation
                            {--apply : Mark the listed accounts as awaiting activation}
                            {--id=* : Limit the review to these account ids}';

    protected $description = 'Revisa cuentas históricas sin acceso y propone las que nunca llegaron a activarse';

    public function handle(): int
    {
        $candidates = $this->candidates();

        if ($candidates->isEmpty()) {
            $this->info('No hay cuentas históricas clasificables. El resto conserva la restricción de acceso.');

            return self::SUCCESS;
        }

        $this->table(['ID', 'Creada'], $candidates->map(fn (User $user) => [$user->id, optional($user->created_at)->format('Y-m-d')]));

        if (! $this->option('apply')) {
            $this->warn("{$candidates->count()} candidata(s). Sin cambios: revisa la lista y repite con --apply.");

            return self::SUCCESS;
        }

        User::whereKey($candidates->modelKeys())->update(['activation_pending_at' => now()]);
        $this->info("{$candidates->count()} cuenta(s) marcadas como pendientes de activación.");

        return self::SUCCESS;
    }

    private function candidates()
    {
        $query = User::where('role', User::ROLE_VITICULTURIST)
            ->where('can_login', false)
            ->where('password_must_reset', false)
            ->where(fn (Builder $third) => $this->createdBySomeoneElse($third));

        foreach (self::UNTOUCHED_COLUMNS as $column) {
            $query->whereNull($column);
        }

        if ($this->option('id') !== []) {
            $query->whereKey($this->option('id'));
        }

        return $query->whereKeyNot($this->accountsWithAdminAccessEvents())->get(['id', 'created_at']);
    }

    private function createdBySomeoneElse(Builder $query): void
    {
        $query->whereExists(fn ($relation) => $relation->from('winery_viticulturist')
            ->whereColumn('winery_viticulturist.viticulturist_id', 'users.id')
            ->whereColumn('winery_viticulturist.assigned_by', '!=', 'users.id')
            ->whereIn('winery_viticulturist.source', [WineryViticulturist::SOURCE_OWN, WineryViticulturist::SOURCE_VITICULTURIST]))
            ->orWhereExists(fn ($relation) => $relation->from('supervisor_viticulturist')
                ->whereColumn('supervisor_viticulturist.viticulturist_id', 'users.id')
                ->whereColumn('supervisor_viticulturist.assigned_by', '!=', 'users.id'));
    }

    private function accountsWithAdminAccessEvents(): array
    {
        return DB::table('security_events')
            ->whereIn('event', self::ADMIN_ACCESS_EVENTS)
            ->get(['user_id', 'context'])
            ->flatMap(function (object $event) {
                $context = json_decode($event->context ?? '[]', true) ?: [];

                return [$event->user_id, ...($context['user_ids'] ?? [])];
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
