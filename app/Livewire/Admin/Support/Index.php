<?php

namespace App\Livewire\Admin\Support;

use App\Livewire\Concerns\WithReadOnlyGuard;
use App\Livewire\Concerns\WithSafeCsvExport;
use App\Livewire\Concerns\WithToastNotifications;
use App\Models\CannedResponse;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\SecurityLogger;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination, WithReadOnlyGuard, WithSafeCsvExport, WithToastNotifications;

    private const STATUSES = ['open', 'in_progress', 'resolved', 'closed'];

    public $search = '';

    public $filterStatus = 'all';

    public $filterType = 'all';

    public $filterPriority = 'all';

    public $selectedTicket = null;

    public $newComment = '';

    public bool $isInternal = false;   // nota interna del ticket abierto

    public $assignTo = '';

    protected $queryString = [
        'search', 'filterStatus', 'filterType', 'filterPriority',
    ];

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingFilterStatus()
    {
        $this->resetPage();
    }

    public function updatingFilterType()
    {
        $this->resetPage();
    }

    public function updatingFilterPriority()
    {
        $this->resetPage();
    }

    public function selectTicket($ticketId)
    {
        $this->selectedTicket = SupportTicket::with(['user', 'comments.user', 'assignedTo'])
            ->findOrFail($ticketId);
        $this->newComment = '';
        $this->isInternal = false;
        $this->assignTo = $this->selectedTicket->assigned_to ?? '';
    }

    public function closeTicketDetail()
    {
        $this->selectedTicket = null;
        $this->newComment = '';
        $this->isInternal = false;
        $this->assignTo = '';
    }

    public function assignTicket()
    {
        if ($this->isReadOnly()) {
            return;
        }

        if (! $this->selectedTicket) {
            $this->toastError(__('No hay ticket seleccionado.'));

            return;
        }

        $assigneeId = $this->assignTo === '' || $this->assignTo === null ? null : (int) $this->assignTo;

        if ($assigneeId !== null && ! User::where('role', User::ROLE_ADMIN)->whereKey($assigneeId)->exists()) {
            $this->toastError(__('El responsable debe ser un administrador.'));

            return;
        }

        $previousAssignee = $this->selectedTicket->assigned_to;
        $this->selectedTicket->update(['assigned_to' => $assigneeId]);
        $this->selectedTicket = $this->selectedTicket->fresh(['assignedTo']);

        SecurityLogger::logSecurityEvent('support_ticket_assigned', [
            'admin_id' => Auth::id(),
            'ticket_id' => $this->selectedTicket->id,
            'ticket_title' => $this->selectedTicket->title,
            'from_user_id' => $previousAssignee,
            'to_user_id' => $assigneeId,
        ]);

        $this->toastSuccess(__('Ticket asignado correctamente.'));
    }

    public function changeStatus($status)
    {
        if ($this->isReadOnly()) {
            return;
        }

        if (! $this->selectedTicket) {
            $this->toastError(__('No hay ticket seleccionado.'));

            return;
        }

        if (! in_array($status, self::STATUSES, true)) {
            $this->toastError(__('Estado no válido.'));

            return;
        }

        $previousStatus = $this->selectedTicket->status;

        if ($previousStatus === $status) {
            return;
        }

        $this->selectedTicket->update([
            'status' => $status,
            'resolved_at' => match ($status) {
                'resolved' => now(),
                'closed' => $this->selectedTicket->resolved_at,
                default => null,
            },
            'closed_at' => $status === 'closed' ? now() : null,
        ]);

        $this->selectedTicket = $this->selectedTicket->fresh();

        SecurityLogger::logSecurityEvent('support_ticket_status_changed', [
            'admin_id' => Auth::id(),
            'ticket_id' => $this->selectedTicket->id,
            'ticket_title' => $this->selectedTicket->title,
            'from_status' => $previousStatus,
            'to_status' => $status,
        ]);

        $this->toastSuccess(__('Estado del ticket actualizado.'));
    }

    public function deleteTicket($ticketId)
    {
        if ($this->isReadOnly()) {
            return;
        }

        $ticketId = (int) $ticketId;
        $ticket = SupportTicket::findOrFail($ticketId);
        $title = $ticket->title;

        if ($this->selectedTicket && $this->selectedTicket->id === $ticketId) {
            $this->closeTicketDetail();
        }

        SecurityLogger::logSecurityEvent('support_ticket_deleted', [
            'admin_id' => Auth::id(),
            'ticket_id' => $ticketId,
            'ticket_title' => $title,
            'user_id' => $ticket->user_id,
        ]);

        $ticket->delete();
        $this->toastSuccess("Ticket \"{$title}\" eliminado.");
    }

    public function selectCannedResponse(int $id): void
    {
        $response = CannedResponse::find($id);
        if ($response) {
            $this->newComment = $response->body;
        }
    }

    public function addComment()
    {
        if ($this->isReadOnly()) {
            return;
        }

        $this->validate(['newComment' => 'required|string|min:3']);

        if (! $this->selectedTicket) {
            $this->toastError(__('No hay ticket seleccionado.'));

            return;
        }

        $this->selectedTicket->comments()->create([
            'user_id' => auth()->id(),
            'comment' => $this->newComment,
            'is_internal' => $this->isInternal,
        ]);

        $wasInternal = $this->isInternal;
        $this->newComment = '';
        $this->isInternal = false;
        $this->selectedTicket = $this->selectedTicket->fresh(['comments.user']);
        $this->toastSuccess($wasInternal ? __('Nota interna añadida.') : __('Comentario añadido.'));
    }

    public function exportCsv()
    {
        $tickets = $this->filteredQuery()->get();
        $filename = 'tickets_'.now()->format('Y-m-d_H-i-s').'.csv';

        $this->auditCsvExport('support_tickets', $tickets->count(), ['status' => $this->filterStatus, 'type' => $this->filterType, 'priority' => $this->filterPriority, 'search' => $this->search]);

        return response()->streamDownload(function () use ($tickets) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['ID', 'Título', 'Usuario', 'Email', 'Estado', 'Prioridad', 'Tipo', 'Creado']);

            foreach ($tickets as $ticket) {
                fputcsv($handle, $this->csvSafeRow([
                    $ticket->id,
                    $ticket->title,
                    $ticket->user->name ?? '',
                    $ticket->user->email ?? '',
                    $ticket->status,
                    $ticket->priority,
                    $ticket->type,
                    $ticket->created_at->format('d/m/Y H:i'),
                ]));
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function render()
    {
        $tickets = $this->filteredQuery()->paginate(20);

        $realBase = SupportTicket::query();
        $stats = [
            'total' => $realBase->count(),
            'open' => (clone $realBase)->open()->count(),
            'in_progress' => (clone $realBase)->where('status', 'in_progress')->count(),
            'resolved' => (clone $realBase)->where('status', 'resolved')->count(),
            'closed' => (clone $realBase)->where('status', 'closed')->count(),
        ];

        $cannedResponses = \Illuminate\Support\Facades\Schema::hasTable('support_canned_responses')
            ? CannedResponse::orderBy('sort_order')->orderBy('title')->get(['id', 'title', 'category'])
            : collect();

        return view('livewire.admin.support.index', [
            'tickets' => $tickets,
            'stats' => $stats,
            'cannedResponses' => $cannedResponses,
        ])->layout('layouts.app', [
            'title' => __('Tickets de Soporte - Admin - Agro365'),
            'description' => __('Gestiona todos los tickets de soporte del sistema'),
        ]);
    }

    private function filteredQuery()
    {
        $query = SupportTicket::with(['user', 'assignedTo'])->latest();

        if ($this->search) {
            $query->where(function ($q) {
                $q->where('title', 'like', '%'.$this->search.'%')
                    ->orWhere('description', 'like', '%'.$this->search.'%')
                    ->orWhereHas('user', function ($q) {
                        $q->where('name', 'like', '%'.$this->search.'%')
                            ->orWhere('email', 'like', '%'.$this->search.'%');
                    });
            });
        }

        if ($this->filterStatus !== 'all') {
            if ($this->filterStatus === 'open') {
                $query->open();
            } else {
                $query->where('status', $this->filterStatus);
            }
        }

        if ($this->filterType !== 'all') {
            $query->ofType($this->filterType);
        }

        if ($this->filterPriority !== 'all') {
            $query->where('priority', $this->filterPriority);
        }

        return $query;
    }
}
