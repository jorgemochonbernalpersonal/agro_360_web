<x-agro.form-card
    :title="__('Editar Vino') . ' — ' . $wine->name"
    :description="__('Modifica los datos del vino y consulta su historial de operaciones.')"
    icon="beaker"
    icon-color="from-purple-500 to-purple-700"
    :back-url="roleRoute('wines.index')"
>
    <form wire:submit="save" class="space-y-8">
        <x-agro.form-section title="{{ __('Identificación') }}" color="purple">
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                <flux:field class="md:col-span-2">
                    <flux:label required>{{ __('Nombre del vino') }}</flux:label>
                    <flux:input wire:model="name" type="text" required />
                    <flux:error name="name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Código interno') }}</flux:label>
                    <flux:input wire:model="internal_code" type="text" />
                    <flux:error name="internal_code" />
                </flux:field>

                <flux:field>
                    <flux:label required>{{ __('Tipo de vino') }}</flux:label>
                    <flux:select wire:model="wine_type" required>
                        @foreach($types as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="wine_type" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Añada') }}</flux:label>
                    <flux:input wire:model="vintage" type="number" min="1900" max="{{ date('Y') + 1 }}" />
                    <flux:error name="vintage" />
                </flux:field>

                <flux:field>
                    <flux:label required>{{ __('Estado') }}</flux:label>
                    <flux:select wire:model="status" required>
                        @foreach($statuses as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="status" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Crianza') }}</flux:label>
                    <flux:select wire:model="aging_type">
                        <flux:select.option value="">{{ __('Sin especificar') }}</flux:select.option>
                        @foreach($agingTypes as $key => $label)
                            <flux:select.option value="{{ $key }}">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="aging_type" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Categoría / DOP') }}</flux:label>
                    <flux:select wire:model="category">
                        <flux:select.option value="">{{ __('Sin especificar') }}</flux:select.option>
                        @foreach($categories as $key => $label)
                            <flux:select.option value="{{ $key }}">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="category" />
                </flux:field>

                <flux:field class="md:col-span-2">
                    <flux:label>{{ __('Variedad / Coupage') }}</flux:label>
                    <flux:input wire:model="variety" type="text" />
                    <flux:error name="variety" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Volumen (litros)') }}</flux:label>
                    <flux:input wire:model="volume_liters" type="number" step="0.001" min="0" />
                    <flux:error name="volume_liters" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Enólogo responsable') }}</flux:label>
                    <flux:select wire:model="oenologist_id">
                        <flux:select.option value="">{{ __('Sin asignar') }}</flux:select.option>
                        @foreach($oenologists as $oenologist)
                            <flux:select.option value="{{ $oenologist->id }}">{{ $oenologist->full_name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="oenologist_id" />
                </flux:field>

                <div class="flex flex-col gap-3 justify-center">
                    <flux:checkbox wire:model="is_must" :label="__('Es mosto (sin fermentar)')" />
                    <flux:checkbox wire:model="is_organic" :label="__('Producción ecológica')" />
                </div>
            </div>
        </x-agro.form-section>

        <x-agro.form-section title="{{ __('Notas') }}" color="green">
            <flux:field>
                <flux:label>{{ __('Observaciones') }}</flux:label>
                <flux:textarea wire:model="notes" rows="3" />
                <flux:error name="notes" />
            </flux:field>
        </x-agro.form-section>

        <x-agro.form-actions :cancel-url="roleRoute('wines.index')" :submit-label="__('Actualizar vino')" />
    </form>

    {{-- Historial de operaciones --}}
    @php $processes = $wine->processDetails()->with(['container', 'unitOfMeasurement'])->get(); @endphp
    <x-agro.card class="mt-6">
        <x-slot:header>
            <div class="flex items-center justify-between gap-3">
                <div class="flex items-center gap-3">
                    <div class="w-8 h-8 bg-zinc-100 rounded-lg flex items-center justify-center">
                        <flux:icon icon="list-bullet" class="size-4 text-zinc-500" />
                    </div>
                    <h3 class="text-sm font-semibold text-zinc-700">{{ __('Historial de operaciones') }}</h3>
                </div>
                <flux:button :href="roleRoute('wines.process.create', $wine)" variant="ghost" size="sm" icon="plus" wire:navigate>
                    {{ __('Añadir operación') }}
                </flux:button>
            </div>
        </x-slot:header>
        @if($processes->count())
            <div class="space-y-2">
                @foreach($processes as $p)
                    <div class="flex items-start gap-4 p-3 rounded-lg bg-zinc-50 hover:bg-zinc-100 transition-colors">
                        <div class="text-xs text-zinc-400 w-20 shrink-0 pt-0.5">
                            {{ $p->start_date->format('d/m/Y') }}
                        </div>
                        <div class="flex-1 min-w-0">
                            <div class="font-medium text-sm text-zinc-900">{{ $p->process_type_label }}</div>
                            @if($p->container)
                                <div class="text-xs text-zinc-500">{{ $p->container->name }}</div>
                            @endif
                            @if($p->observations)
                                <div class="text-xs text-zinc-400 mt-0.5 truncate">{{ $p->observations }}</div>
                            @endif
                        </div>
                        @if($p->quantity)
                            <div class="text-xs text-zinc-600 shrink-0 font-medium">
                                {{ number_format($p->quantity, 0) }} {{ $p->unitOfMeasurement?->symbol }}
                            </div>
                        @endif
                        @if($p->end_date)
                            <flux:badge color="green" size="sm">✓ {{ $p->end_date->format('d/m/Y') }}</flux:badge>
                        @else
                            <flux:badge color="blue" size="sm">{{ __('En curso') }}</flux:badge>
                        @endif
                    </div>
                @endforeach
            </div>
        @else
            <x-agro.empty-state icon="list-bullet" :title="__('Sin operaciones registradas')" />
        @endif
    </x-agro.card>
</x-agro.form-card>
