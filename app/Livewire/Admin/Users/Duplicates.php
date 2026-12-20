<?php

namespace App\Livewire\Admin\Users;

use App\Livewire\Concerns\WithToastNotifications;
use App\Models\User;
use Livewire\Component;

class Duplicates extends Component
{
    use WithToastNotifications;

    public string $mode = 'email';

    public function merge(): void
    {
        $this->toastError(__('La fusión de cuentas está deshabilitada temporalmente para proteger los datos asociados a las cuentas.'));
    }

    public function render()
    {
        $groups = collect();

        if ($this->mode === 'email') {
            // Find emails with common domain/prefix — group by normalized email
            $users = User::query()
                ->orderBy('email')
                ->get(['id', 'name', 'email', 'role', 'can_login', 'created_at', 'email_verified_at']);

            // Group by email prefix (before +) and domain
            $buckets = [];
            foreach ($users as $user) {
                $normalized = strtolower(preg_replace('/\+[^@]*/', '', $user->email));
                $buckets[$normalized][] = $user;
            }

            $groups = collect($buckets)->filter(fn ($g) => count($g) > 1)->values();

        } else {
            // Group by normalized name (lowercase, no extra spaces)
            $users = User::query()
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'can_login', 'created_at', 'email_verified_at']);

            $buckets = [];
            foreach ($users as $user) {
                $key = strtolower(preg_replace('/\s+/', ' ', trim($user->name)));
                $buckets[$key][] = $user;
            }

            $groups = collect($buckets)->filter(fn ($g) => count($g) > 1)->values();
        }

        return view('livewire.admin.users.duplicates', compact('groups'))
            ->layout('layouts.app', [
                'title' => __('Duplicados - Admin - Agro365'),
                'description' => __('Detección de cuentas duplicadas'),
            ]);
    }
}
