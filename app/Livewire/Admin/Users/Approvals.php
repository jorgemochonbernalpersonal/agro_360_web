<?php

namespace App\Livewire\Admin\Users;

use App\Livewire\Concerns\WithReadOnlyGuard;
use App\Livewire\Concerns\WithToastNotifications;
use App\Models\User;
use App\Services\Accounts\AccountDeletionService;
use App\Services\SecurityLogger;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

class Approvals extends Component
{
    use WithPagination, WithReadOnlyGuard, WithToastNotifications;

    public string $search = '';

    protected $queryString = ['search' => ['except' => '']];

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function approve(int $userId): void
    {
        if ($this->isReadOnly()) {
            return;
        }

        $user = $this->pendingUser($userId);
        $user->can_login = true;
        $user->save();

        SecurityLogger::logSecurityEvent('user_approved_by_admin', [
            'admin_id' => Auth::id(),
            'user_id' => $user->id,
            'user_email' => $user->email,
        ]);

        $this->toastSuccess("{$user->name} aprobado — puede iniciar sesión.");
    }

    public function reject(int $userId): void
    {
        if ($this->isReadOnly()) {
            return;
        }

        $user = $this->pendingUser($userId);

        $name = $user->name;
        $email = $user->email;

        $reason = app(AccountDeletionService::class)->delete($user);

        if ($reason !== null) {
            $this->toastError($reason);

            return;
        }

        SecurityLogger::logSecurityEvent('user_rejected_by_admin', [
            'admin_id' => Auth::id(),
            'user_id' => $user->id,
            'user_email' => $email,
        ]);

        $this->toastSuccess("Cuenta de \"{$name}\" eliminada.");
    }

    public function render()
    {
        $query = $this->pendingQuery()->orderBy('email_verified_at');

        if ($this->search) {
            $s = '%'.$this->search.'%';
            $query->where(fn ($q) => $q->where('name', 'like', $s)->orWhere('email', 'like', $s));
        }

        $pending = $query->paginate(20);
        $total = $this->pendingQuery()->count();

        return view('livewire.admin.users.approvals', compact('pending', 'total'))
            ->layout('layouts.app', [
                'title' => __('Aprobaciones - Admin - Agro365'),
                'description' => __('Usuarios verificados pendientes de activación manual'),
            ]);
    }

    private function pendingUser(int $userId): User
    {
        return $this->pendingQuery()->findOrFail($userId);
    }

    private function pendingQuery()
    {
        return User::query()
            ->where('can_login', false)
            ->whereNotNull('email_verified_at')
            ->where('role', '!=', User::ROLE_ADMIN);
    }
}
