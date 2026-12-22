@component('mail::message')
# {{ __('Contraseña de firma digital cambiada') }}

{{ __('Hola') }} **{{ $user->name }}**,

{{ __('Se ha cambiado la contraseña de firma digital de tu cuenta.') }}

- **{{ __('Fecha y hora:') }}** {{ $changedAt }}
- **{{ __('Dirección IP:') }}** {{ $ipAddress }}

{{ __('Si **no has realizado** este cambio, tu cuenta podría estar comprometida. Por favor:') }}

1. {{ __('Cambia inmediatamente tu contraseña de acceso') }}
2. {{ __('Revisa tu actividad reciente') }}
3. {{ __('Contacta con nuestro equipo de soporte') }}

{{ __('El equipo de :app', ['app' => config('app.name')]) }}
@endcomponent
