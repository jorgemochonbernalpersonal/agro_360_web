<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Accounts\AccountDeletionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PurgeAbandonedGhosts extends Command
{
    protected $signature = 'viticulturists:purge-abandoned-ghosts
                            {--dry-run : List abandoned ghosts without deleting}
                            {--days=90 : Days since creation to consider abandoned}';

    protected $description = 'Elimina viticultores ghost que nunca fueron invitados ni activados tras un periodo de inactividad';

    public function handle(AccountDeletionService $accounts): int
    {
        $days = (int) $this->option('days');
        $dryRun = $this->option('dry-run');
        $cutoff = now()->subDays($days);

        $abandoned = User::where('role', 'viticulturist')
            ->where('can_login', false)
            ->whereNull('invitation_token')
            ->whereNull('invitation_sent_at')
            ->where('created_at', '<', $cutoff)
            ->get(['id', 'name', 'email', 'dni', 'created_at']);

        if ($abandoned->isEmpty()) {
            $this->info('No hay viticultores ghost abandonados.');

            return self::SUCCESS;
        }

        $blockedIds = $abandoned
            ->filter(fn (User $ghost) => $accounts->blockReason($ghost) !== null)
            ->pluck('id');
        $safeIds = $abandoned->pluck('id')->diff($blockedIds);
        $safeGhosts = $abandoned->whereIn('id', $safeIds);
        $blockedGhosts = $abandoned->whereIn('id', $blockedIds);

        if ($safeGhosts->isNotEmpty()) {
            $this->info("── Ghosts sin datos asociados ({$safeGhosts->count()}) ──");
            $this->table(
                ['ID', 'Nombre', 'Email', 'DNI', 'Creado'],
                $safeGhosts->map(fn ($u) => [
                    $u->id,
                    $u->name,
                    str_starts_with($u->email, 'viticultores.') ? '(placeholder)' : $u->email,
                    $u->dni ?? '—',
                    $u->created_at->format('Y-m-d H:i'),
                ])
            );
        }

        if ($blockedGhosts->isNotEmpty()) {
            $this->warn("── Ghosts CON datos asociados ({$blockedGhosts->count()}) — requieren revisión manual ──");
            $this->table(
                ['ID', 'Nombre', 'Email', 'DNI', 'Creado'],
                $blockedGhosts->map(fn ($u) => [
                    $u->id,
                    $u->name,
                    str_starts_with($u->email, 'viticultores.') ? '(placeholder)' : $u->email,
                    $u->dni ?? '—',
                    $u->created_at->format('Y-m-d H:i'),
                ])
            );
        }

        if ($safeGhosts->isEmpty()) {
            $this->warn('Todos los ghosts tienen datos asociados. No se puede eliminar ninguno automáticamente.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->warn("Modo dry-run: {$safeGhosts->count()} eliminable(s), {$blockedGhosts->count()} con datos. Sin cambios.");

            return self::SUCCESS;
        }

        if (! $this->confirm("¿Eliminar {$safeGhosts->count()} viticultor(es) ghost sin datos? (Se eliminan también sus relaciones winery_viticulturist via CASCADE)")) {
            $this->info('Operación cancelada.');

            return self::SUCCESS;
        }

        $deletedIds = $safeGhosts
            ->filter(fn (User $ghost) => $accounts->delete($ghost) === null)
            ->pluck('id')
            ->values();

        Log::info('PurgeAbandonedGhosts: usuarios eliminados', [
            'count' => $deletedIds->count(),
            'user_ids' => $deletedIds->toArray(),
            'blocked_ids' => $blockedIds->values()->toArray(),
        ]);

        $this->info("✓ {$deletedIds->count()} viticultor(es) ghost eliminados.");

        if ($blockedGhosts->isNotEmpty()) {
            $this->warn("⚠ {$blockedGhosts->count()} ghost(s) con datos que conservar no fueron eliminados.");
        }

        return self::SUCCESS;
    }
}
