<div class="space-y-6 animate-fade-in">
    <x-agro.page-header
        title="Contactos de herramientas"
        description="Emails captados en las herramientas públicas gratuitas (/herramientas)"
    >
        <x-slot:actions>
            <flux:button wire:click="resetFilters" variant="ghost" icon="arrow-path">Resetear filtros</flux:button>
            <flux:button wire:click="export" icon="arrow-down-tray">Exportar CSV</flux:button>
        </x-slot:actions>
    </x-agro.page-header>

    <div class="grid grid-cols-2 lg:grid-cols-3 gap-4">
        <x-agro.stat-card label="Total" :value="$stats['total']" icon="users" color="blue" />
        <x-agro.stat-card label="Sin contactar" :value="$stats['pending']" icon="envelope" color="orange" />
        <x-agro.stat-card label="Últimos 7 días" :value="$stats['last7']" icon="calendar" color="agro" />
    </div>

    <x-agro.filter-bar>
        <x-agro.filter-select wire:model.live="filterStatus" aria-label="{{ __('Estado de contacto') }}">
            <option value="">Todos</option>
            <option value="pending">Sin contactar</option>
            <option value="contacted">Contactados</option>
        </x-agro.filter-select>

        <x-agro.filter-select wire:model.live="filterTool" aria-label="{{ __('Herramienta') }}">
            <option value="">Todas las herramientas</option>
            @foreach ($tools as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </x-agro.filter-select>

        <x-agro.filter-select wire:model.live="filterProfile" aria-label="{{ __('Perfil') }}">
            <option value="">Todos los perfiles</option>
            @foreach ($profiles as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </x-agro.filter-select>

        <x-agro.filter-input wire:model.live.debounce.300ms="search" placeholder="Buscar email o nombre..." />
    </x-agro.filter-bar>

    @if ($leads->isEmpty())
        <x-agro.data-table
            emptyIcon="envelope"
            emptyMessage="Sin contactos"
            emptyDescription="Todavía no ha dejado nadie su email con estos filtros."
        />
    @else
        <x-agro.data-table :headers="['Fecha', 'Contacto', 'Perfil', 'Herramienta', 'Nota test', 'Estado']">
            @foreach ($leads as $lead)
                <x-agro.table-row wire:key="lead-{{ $lead->id }}">
                    <x-agro.table-cell class="text-zinc-500">{{ $lead->created_at->format('d/m/Y H:i') }}</x-agro.table-cell>
                    <x-agro.table-cell>
                        <a href="mailto:{{ $lead->email }}" class="font-medium text-zinc-900 hover:underline">{{ $lead->email }}</a>
                        @if ($lead->name)
                            <p class="text-xs text-zinc-500">{{ $lead->name }}</p>
                        @endif
                    </x-agro.table-cell>
                    <x-agro.table-cell>{{ $lead->profileLabel() }}</x-agro.table-cell>
                    <x-agro.table-cell>{{ $this->toolTitle($lead->tool) }}</x-agro.table-cell>
                    <x-agro.table-cell>{{ isset($lead->context['score']) ? $lead->context['score'].' %' : '—' }}</x-agro.table-cell>
                    <x-agro.table-cell>
                        <button type="button" wire:click="toggleContacted({{ $lead->id }})" @class([
                            'inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold',
                            'bg-agro-50 text-agro-700' => $lead->contacted_at,
                            'bg-orange-50 text-orange-700' => ! $lead->contacted_at,
                        ])>
                            {{ $lead->contacted_at ? 'Contactado '.$lead->contacted_at->format('d/m') : 'Sin contactar' }}
                        </button>
                    </x-agro.table-cell>
                </x-agro.table-row>
            @endforeach
            <x-slot name="pagination">
                <x-agro.pagination :paginator="$leads" />
            </x-slot>
        </x-agro.data-table>
    @endif
</div>
