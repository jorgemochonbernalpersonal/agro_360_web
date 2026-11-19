<?php

namespace App\Livewire\Viticulturist\Support;

use App\Livewire\Concerns\WithToastNotifications;
use App\Models\SupportTicket;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination, WithToastNotifications;

    public $search = '';

    public $filterStatus = 'all';

    public $filterType = 'all';

    public $selectedTicket = null;

    public $newComment = '';

    protected $queryString = ['search', 'filterStatus', 'filterType'];

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function selectTicket($ticketId)
    {
        // Acción pública de Livewire: el id llega del cliente, así que la
        // consulta se acota al usuario autenticado (un ticket ajeno → 404).
        $this->selectedTicket = SupportTicket::with(['user', 'assignedTo'])
            ->forUser(Auth::id())
            ->findOrFail($ticketId);
        $this->newComment = '';
    }

    public function closeTicketDetail()
    {
        $this->selectedTicket = null;
        $this->newComment = '';
    }

    public function addComment()
    {
        $this->validate([
            'newComment' => 'required|string|min:3',
        ]);

        if (! $this->selectedTicket) {
            $this->toastError(__('No hay ticket seleccionado.'));

            return;
        }

        $this->selectedTicket->comments()->create([
            'user_id' => Auth::id(),
            'comment' => $this->newComment,
            'is_internal' => false,
        ]);

        $this->newComment = '';
        $this->toastSuccess(__('Comentario añadido.'));
    }

    public function render()
    {
        $user = Auth::user();

        $query = SupportTicket::with(['user', 'assignedTo'])
            ->forUser($user->id)
            ->latest();

        // Filtrar por búsqueda
        if ($this->search) {
            $query->where(function ($q) {
                $q->where('title', 'like', '%'.$this->search.'%')
                    ->orWhere('description', 'like', '%'.$this->search.'%');
            });
        }

        // Filtrar por estado
        if ($this->filterStatus !== 'all') {
            if ($this->filterStatus === 'open') {
                $query->open();
            } else {
                $query->where('status', $this->filterStatus);
            }
        }

        // Filtrar por tipo
        if ($this->filterType !== 'all') {
            $query->ofType($this->filterType);
        }

        $tickets = $query->paginate(10);

        // Solo comentarios públicos y cargados aquí, no en la propiedad pública:
        // Livewire recarga las relaciones del modelo en cada petición sin filtros.
        $comments = $this->selectedTicket
            ? $this->selectedTicket->comments()->public()->with('user')->get()
            : collect();

        // Stats
        $stats = [
            'total' => SupportTicket::forUser($user->id)->count(),
            'open' => SupportTicket::forUser($user->id)->open()->count(),
            'in_progress' => SupportTicket::forUser($user->id)->where('status', 'in_progress')->count(),
            'resolved' => SupportTicket::forUser($user->id)->where('status', 'resolved')->count(),
        ];

        return view('livewire.viticulturist.support.index', [
            'tickets' => $tickets,
            'stats' => $stats,
            'comments' => $comments,
        ])->layout('layouts.app', [
            'title' => __('Soporte Técnico - Agro365'),
            'description' => __('Centro de soporte y ayuda. Gestiona tus consultas, reporta incidencias y obtén asistencia técnica para tu cuenta.'),
        ]);
    }
}
