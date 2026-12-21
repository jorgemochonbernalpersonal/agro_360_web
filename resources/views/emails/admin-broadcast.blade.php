@component('mail::message')
<h1>{{ __('Comunicación del equipo') }}</h1>

<p class="user-text">{!! str_replace(["\r", "\n"], '', nl2br(e($broadcastMessage))) !!}</p>

@component('mail::subcopy')
{{ __('Has recibido este email porque tienes una cuenta en Agro365.') }}
@endcomponent
@endcomponent
