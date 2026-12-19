<flux:modal wire:model="showDeleteModal" class="w-full max-w-lg">
    <div class="p-6">
        <div class="flex items-center gap-3 mb-4">
            <div class="p-2 rounded-lg bg-red-50">
                <flux:icon icon="exclamation-triangle" class="size-5 text-red-600" />
            </div>
            <div>
                <h3 class="text-base font-semibold text-zinc-900">{{ __('Eliminar usuario') }}</h3>
                @unless($deleteBlockedReason)
                    <p class="text-xs text-zinc-500">{{ __('Esta acción no se puede deshacer.') }}</p>
                @endunless
            </div>
        </div>

        @if($deleteBlockedReason)
            <flux:callout variant="warning" icon="lock-closed">
                <flux:callout.text>{{ $deleteBlockedReason }}</flux:callout.text>
            </flux:callout>
        @else
            <p class="text-sm text-zinc-700">
                {{ __('Vas a eliminar a :name. La cuenta y su configuración se borrarán de forma permanente.', ['name' => $name]) }}
            </p>
        @endif

        @if(count($deleteCounts) > 0)
            <ul class="mt-3 space-y-1.5 rounded-lg bg-zinc-50 border border-zinc-200 p-3">
                @foreach($deleteCounts as $label => $count)
                    <li class="flex items-center justify-between text-sm">
                        <span class="text-zinc-700">{{ $label }}</span>
                        <span class="font-semibold text-zinc-900">{{ $count }}</span>
                    </li>
                @endforeach
            </ul>
        @endif

        <div class="flex justify-end gap-3 mt-6 pt-4 border-t border-zinc-100">
            <flux:button variant="ghost" wire:click="closeDeleteModal">{{ __('Cancelar') }}</flux:button>
            @unless($deleteBlockedReason)
                <flux:button variant="danger" icon="trash" wire:click="deleteUser">{{ __('Eliminar definitivamente') }}</flux:button>
            @endunless
        </div>
    </div>
</flux:modal>
