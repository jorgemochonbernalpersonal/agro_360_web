@props(['status' => null, 'active' => true, 'label' => null, 'type' => 'default', 'color' => null])

@php
    $state = $status ?? $active;
    $isTextual = is_string($state) && ! in_array($state, ['', '0', '1'], true);
    $isActive = ! $isTextual && (bool) $state;

    $text = match (true) {
        $label !== null => $label,
        $slot->isNotEmpty() => $slot,
        $isTextual => $state,
        default => $isActive ? __('Activa') : __('Inactiva'),
    };

    $tone = match (true) {
        $color !== null => $color,
        $type !== 'default' => $type,
        $isTextual => 'zinc',
        default => null,
    };
@endphp

@if($tone === null)
    <span {{ $attributes->only('class')->class('inline-flex items-center gap-1.5') }}>
        <span class="relative flex size-2">
            @if($isActive)
                <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-agro-400 opacity-75"></span>
                <span class="relative inline-flex size-2 rounded-full bg-agro-500"></span>
            @else
                <span class="relative inline-flex size-2 rounded-full bg-zinc-300"></span>
            @endif
        </span>
        <span class="text-xs font-medium {{ $isActive ? 'text-agro-700' : 'text-zinc-400' }}">
            {{ $text }}
        </span>
    </span>
@else
    @php
        $colorAliases = [
            'success' => 'green',
            'warning' => 'yellow',
            'danger'  => 'red',
            'info'    => 'blue',
            'agro'    => 'green',
            'gray'    => 'zinc',
        ];
        // Paleta de flux:badge en Flux 2.10; cualquier otro valor se pinta en zinc.
        $fluxColors = ['zinc', 'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'blue', 'indigo', 'violet', 'purple', 'fuchsia', 'pink', 'rose'];
        $badgeColor = $colorAliases[$tone] ?? (in_array($tone, $fluxColors, true) ? $tone : 'zinc');
    @endphp
    <flux:badge :color="$badgeColor" size="sm" {{ $attributes->only('class') }}>{{ $text }}</flux:badge>
@endif
