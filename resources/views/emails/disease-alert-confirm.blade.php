@component('mail::message')
<h1>{{ __('Alertas gratuitas de mildiu y oídio') }}</h1>

<p>{{ __('Alguien (esperamos que hayas sido tú) ha solicitado recibir avisos gratuitos de riesgo de mildiu y oídio para :municipality en esta dirección de email.', ['municipality' => $municipalityName]) }}</p>

<p>{{ __('Para empezar a recibir las alertas, confirma tu suscripción pulsando el siguiente botón. Si no has sido tú, puedes ignorar este email: no se enviará ningún aviso sin confirmar.') }}</p>

@component('mail::button', ['url' => $confirmUrl])
{{ __('Confirmar suscripción') }}
@endcomponent

<p>{{ __('Si el botón no funciona, copia y pega este enlace en tu navegador:') }}<br><a href="{{ $confirmUrl }}">{{ $confirmUrl }}</a></p>

@component('mail::subcopy')
{{ __('Recibes este email porque se ha solicitado una suscripción a las alertas públicas de Agro365 con tu dirección.') }}
@endcomponent
@endcomponent
