<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Accounts\AccountDeletionService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class CleanupUnverifiedUsers extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'users:cleanup-unverified {--hours=24 : Número de horas antes de eliminar}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Elimina usuarios no verificados después de 24 horas (o el tiempo especificado)';

    /**
     * Execute the console command.
     */
    public function handle(AccountDeletionService $accounts)
    {
        $hours = (int) $this->option('hours');
        $cutoffDate = Carbon::now()->subHours($hours);

        $this->info("Buscando usuarios no verificados creados antes de: {$cutoffDate->format('Y-m-d H:i:s')}");

        $unverifiedUsers = User::whereNull('email_verified_at')
            ->where('role', '!=', User::ROLE_ADMIN)
            ->where('can_login', true)
            ->where('created_at', '<=', $cutoffDate)
            ->get();

        if ($unverifiedUsers->isEmpty()) {
            $this->info('No se encontraron usuarios no verificados para eliminar.');

            return Command::SUCCESS;
        }

        $this->info("Se encontraron {$unverifiedUsers->count()} usuario(s) no verificado(s) para eliminar.");

        $deletedCount = 0;

        foreach ($unverifiedUsers as $user) {
            $reason = $accounts->delete($user);

            if ($reason !== null) {
                $this->warn("Se conserva el usuario {$user->email}: {$reason}");

                continue;
            }

            $this->line("Eliminado usuario: {$user->email} (ID: {$user->id}, Rol: {$user->role})");
            $deletedCount++;
        }

        $this->info("✅ Se eliminaron {$deletedCount} usuario(s) no verificado(s) y todas sus relaciones.");

        return Command::SUCCESS;
    }
}
