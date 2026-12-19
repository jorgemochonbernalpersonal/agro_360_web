<div class="space-y-6 animate-fade-in">
    <x-agro.page-header
        title="{{ __('Detección de Duplicados') }}"
        :description="__('Cuentas con email o nombre idéntico — posibles registros duplicados')"
    >
        <x-slot:actions>
            <div class="flex gap-2">
                <flux:button wire:click="$set('mode','email')" :variant="$mode === 'email' ? 'primary' : 'ghost'" size="sm">{{ __('Por email') }}</flux:button>
                <flux:button wire:click="$set('mode','name')"  :variant="$mode === 'name'  ? 'primary' : 'ghost'" size="sm">{{ __('Por nombre') }}</flux:button>
            </div>
        </x-slot:actions>
    </x-agro.page-header>

    <flux:callout variant="warning" icon="lock-closed">
        <flux:callout.text>
            {{ __('La fusión de cuentas está deshabilitada temporalmente para proteger los datos asociados a las cuentas.') }}
            {{ __('Puedes consultar cada cuenta y desactivar la que no deba usarse.') }}
        </flux:callout.text>
    </flux:callout>

    @if($groups->isEmpty())
        <x-agro.empty-state
            icon="check-circle"
            :message="__('Sin duplicados detectados')"
            description="No hay cuentas con {{ $mode === 'email' ? 'el mismo email normalizado' : 'el mismo nombre' }}"
        />
    @else
        <div class="space-y-4">
            @foreach($groups as $group)
                <x-agro.card>
                    <div class="flex items-center gap-2 mb-3">
                        <flux:badge color="red" size="sm">{{ count($group) }} cuentas</flux:badge>
                        <span class="text-sm font-semibold text-zinc-700">
                            {{ $mode === 'email' ? $group[0]->email : $group[0]->name }}
                        </span>
                    </div>
                    <div class="space-y-2">
                        @foreach($group as $u)
                            <div class="flex items-center gap-3 p-3 rounded-lg bg-zinc-50 border border-zinc-200">
                                <div class="flex-1 min-w-0">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <a href="{{ route('admin.users.show', $u->id) }}" class="text-sm font-semibold text-zinc-900 hover:text-agro-600">{{ $u->name }}</a>
                                        <flux:badge color="{{ $u->can_login ? 'green' : 'zinc' }}" size="sm">{{ $u->can_login ? __('Activo') : __('Inactivo') }}</flux:badge>
                                        @if($u->email_verified_at) <flux:badge color="blue" size="sm">{{ __('Verificado') }}</flux:badge> @endif
                                    </div>
                                    <p class="text-xs text-zinc-400 mt-0.5">{{ $u->email }} · {{ $u->role }} · Registro: {{ $u->created_at->format('d/m/Y') }}</p>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </x-agro.card>
            @endforeach
        </div>
    @endif
</div>
