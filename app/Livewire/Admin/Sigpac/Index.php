<?php

namespace App\Livewire\Admin\Sigpac;

use App\Livewire\Concerns\WithReadOnlyGuard;
use App\Livewire\Concerns\WithToastNotifications;
use App\Models\SigpacCode;
use App\Services\SecurityLogger;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination, WithReadOnlyGuard, WithToastNotifications;

    public $search = '';

    public $roleFilter = 'all';

    protected $queryString = [
        'search', 'roleFilter',
    ];

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingRoleFilter()
    {
        $this->resetPage();
    }

    public function deleteOrphaned()
    {
        if ($this->isReadOnly()) {
            return;
        }

        $count = SigpacCode::doesntHave('plots')->doesntHave('plotsOld')->delete();

        if ($count === 0) {
            $this->toastError(__('No hay códigos SIGPAC huérfanos.'));

            return;
        }

        SecurityLogger::logSecurityEvent('sigpac_orphaned_deleted', [
            'admin_id' => Auth::id(),
            'count' => $count,
        ]);

        $this->toastSuccess("{$count} código(s) SIGPAC huérfanos eliminados.");
    }

    public function deleteSigpac($sigpacId)
    {
        if ($this->isReadOnly()) {
            return;
        }

        $sigpacId = (int) $sigpacId;

        $sigpac = DB::transaction(function () use ($sigpacId) {
            $sigpac = SigpacCode::whereKey($sigpacId)->doesntHave('plots')->doesntHave('plotsOld')->lockForUpdate()->first();
            $sigpac?->delete();

            return $sigpac;
        });

        if (! $sigpac) {
            $this->toastError(__('El código SIGPAC no existe o tiene parcelas asociadas.'));

            return;
        }

        $code = $sigpac->code;

        SecurityLogger::logSecurityEvent('sigpac_deleted', [
            'admin_id' => Auth::id(),
            'sigpac_id' => $sigpacId,
            'code' => $code,
        ]);

        $this->toastSuccess("Código SIGPAC {$code} eliminado.");
    }

    public function render()
    {
        $query = SigpacCode::query()
            ->with(['plots.viticulturist:id,name,email,role'])
            ->withCount('plots');

        if ($this->search) {
            $search = '%'.strtolower($this->search).'%';
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(code) LIKE ?', [$search])
                    ->orWhereHas('plots.viticulturist', function ($q) use ($search) {
                        $q->whereRaw('LOWER(name) LIKE ?', [$search])
                            ->orWhereRaw('LOWER(email) LIKE ?', [$search]);
                    });
            });
        }

        if ($this->roleFilter !== 'all') {
            $query->whereHas('plots.viticulturist', fn ($q) => $q->where('role', $this->roleFilter));
        }

        $sigpacs = $query->orderBy('code')->paginate(20);

        $realBase = SigpacCode::query();
        $orphanedCount = SigpacCode::doesntHave('plots')->count();

        $stats = [
            'total' => $realBase->count(),
            'orphaned' => $orphanedCount,
            'by_role' => [
                'viticulturist' => (clone $realBase)->whereHas('plots.viticulturist', fn ($q) => $q->where('role', 'viticulturist'))->count(),
                'winery' => (clone $realBase)->whereHas('plots.viticulturist', fn ($q) => $q->where('role', 'winery'))->count(),
                'supervisor' => (clone $realBase)->whereHas('plots.viticulturist', fn ($q) => $q->where('role', 'supervisor'))->count(),
            ],
        ];

        return view('livewire.admin.sigpac.index', [
            'sigpacs' => $sigpacs,
            'stats' => $stats,
        ])->layout('layouts.app', [
            'title' => __('SIGPACs - Admin - Agro365'),
            'description' => __('Visualiza todos los códigos SIGPAC del sistema'),
        ]);
    }
}
