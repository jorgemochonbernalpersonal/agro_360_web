<flux:field>
    <flux:label>{{ __('Contraseña de acceso o contraseña de firma actual') }}</flux:label>
    <flux:input wire:model="currentPasswordForSignature" type="password" viewable autocomplete="current-password" />
    <flux:error name="currentPasswordForSignature" />
</flux:field>
