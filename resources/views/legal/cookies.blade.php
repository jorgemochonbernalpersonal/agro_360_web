@php
    $lifetime = (int) config('session.lifetime');
    $sessionDuration = $lifetime >= 120 && $lifetime % 60 === 0
        ? __(':count horas', ['count' => $lifetime / 60])
        : __(':count minutos', ['count' => $lifetime]);

    $cookies = [
        [config('session.cookie'), __('Mantener tu sesión activa'), $sessionDuration, __('Esencial')],
        ['XSRF-TOKEN', __('Protección contra ataques CSRF'), $sessionDuration, __('Seguridad')],
        ['remember_web_*', __('Recordar sesión (si seleccionas "Recuérdame")'), __('400 días'), __('Funcional')],
        ['app_locale', __('Recordar el idioma elegido'), __('1 año'), __('Funcional')],
        ['agro365_consent', __('Recordar si aceptas o rechazas la analítica'), __('6 meses'), __('Esencial')],
        ['_ga, _ga_*', __('Google Analytics, cargado mediante Google Tag Manager: medir el uso de la web. Solo si aceptas.'), __('Hasta 2 años'), __('Analítica')],
    ];

    if (config('services.recaptcha.enabled')) {
        $cookies[] = ['_GRECAPTCHA', __('Google reCAPTCHA: proteger el inicio de sesión tras varios intentos fallidos'), __('6 meses'), __('Seguridad')];
    }
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">

    <title>Política de Cookies - Agro365 | Software de Gestión Agrícola</title>
    <meta name="description" content="Política de cookies de Agro365: cookies técnicas necesarias y cookies de analítica de Google solo si las aceptas, con sus duraciones.">
    <meta name="robots" content="index, follow">
    <meta name="author" content="Agro365">

    <link rel="canonical" href="{{ url()->current() }}">

    <link rel="alternate" hreflang="es" href="{{ url()->current() }}">
    <link rel="alternate" hreflang="es-ES" href="{{ url()->current() }}">
    <link rel="alternate" hreflang="x-default" href="{{ url()->current() }}">

    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:title" content="Política de Cookies - Agro365">
    <meta property="og:description" content="Política de cookies de Agro365: cookies técnicas necesarias y cookies de analítica de Google solo si las aceptas, con sus duraciones.">
    <meta property="og:image" content="{{ asset('images/logo.png') }}">
    <meta property="og:locale" content="es_ES">
    <meta property="og:site_name" content="Agro365">

    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="Política de Cookies - Agro365">
    <meta name="twitter:description" content="Cookies técnicas necesarias y analítica solo con tu consentimiento.">
    <meta name="twitter:image" content="{{ asset('images/logo.png') }}">

    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">

    @vite(['resources/css/app.css'])
</head>
<body class="bg-gray-50">
    <div class="min-h-screen py-12 px-4 sm:px-6 lg:px-8">
        <div class="max-w-4xl mx-auto">
            <div class="mb-8">
                <a href="{{ url('/') }}" class="inline-flex items-center text-[var(--color-agro-green-dark)] hover:text-[var(--color-agro-green)] mb-4">
                    <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                    </svg>
                    Volver a Inicio
                </a>
                <h1 class="text-4xl font-bold text-gray-900">{{ __('Política de Cookies') }}</h1>
                <p class="mt-2 text-gray-600">{{ __('Última actualización: 21/12/2026') }}</p>
            </div>

            <div class="bg-white rounded-lg shadow-sm p-8 space-y-6">

                <section>
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('¿Qué son las cookies?') }}</h2>
                    <p class="text-gray-700 leading-relaxed">{{ __('Las cookies son pequeños archivos de texto que los sitios web almacenan en tu dispositivo. Agro365 usa cookies técnicas para funcionar y, solo si las aceptas, cookies de analítica.') }}</p>
                </section>

                <section>
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('¿Qué cookies utiliza Agro365?') }}</h2>
                    <div class="overflow-x-auto">
                        <table class="min-w-full border border-gray-300 text-sm">
                            <thead class="bg-gray-100">
                                <tr>
                                    <th class="border border-gray-300 px-4 py-2 text-left font-semibold">{{ __('Nombre') }}</th>
                                    <th class="border border-gray-300 px-4 py-2 text-left font-semibold">{{ __('Propósito') }}</th>
                                    <th class="border border-gray-300 px-4 py-2 text-left font-semibold">{{ __('Duración') }}</th>
                                    <th class="border border-gray-300 px-4 py-2 text-left font-semibold">{{ __('Tipo') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($cookies as [$name, $purpose, $duration, $type])
                                    <tr>
                                        <td class="border border-gray-300 px-4 py-2 font-mono text-xs">{{ $name }}</td>
                                        <td class="border border-gray-300 px-4 py-2">{{ $purpose }}</td>
                                        <td class="border border-gray-300 px-4 py-2">{{ $duration }}</td>
                                        <td class="border border-gray-300 px-4 py-2">
                                            <span class="inline-flex items-center px-2 py-1 rounded-full text-xs font-medium bg-green-100 text-green-800">{{ $type }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="text-gray-700 leading-relaxed mt-4">{{ __('Además, guardamos en el almacenamiento local de tu navegador preferencias de la interfaz, como el menú y los paneles.') }}</p>
                    <p class="text-gray-700 leading-relaxed mt-4">{{ __('En la página de inicio usamos también Plausible, una analítica que no utiliza cookies.') }}</p>
                </section>

                <section>
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('¿Necesito aceptar las cookies?') }}</h2>
                    <div class="border-l-4 border-[var(--color-agro-green-dark)] bg-[var(--color-agro-green-bg)]/40 p-4 rounded-r-lg">
                        <p class="font-semibold text-[var(--color-agro-green-dark)]">{{ __('Solo las de analítica, y puedes rechazarlas.') }}</p>
                        <p class="text-gray-700 mt-1">{{ __('Las cookies técnicas son necesarias para el servicio y no requieren consentimiento. Google Tag Manager no se carga hasta que aceptas, y nunca en las páginas cuyo enlace contiene un código de acceso o un correo.') }}</p>
                    </div>
                    <button type="button" data-consent-open
                            class="mt-4 px-4 py-2.5 rounded-lg bg-agro-700 text-white hover:bg-agro-600 transition-colors font-semibold text-sm">
                        {{ __('Cambiar mi elección') }}
                    </button>
                </section>

                <section>
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('¿Puedo desactivarlas?') }}</h2>
                    <p class="text-gray-700 leading-relaxed">{{ __('Puedes configurar tu navegador para bloquear o eliminar cookies, aunque esto afectará al funcionamiento correcto de la plataforma, ya que las cookies de sesión son necesarias para la autenticación.') }}</p>
                </section>

                <section class="bg-gray-50 p-6 rounded-lg">
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('Contacto') }}</h2>
                    <p class="text-gray-700">
                        Para cualquier consulta sobre el uso de cookies:
                        📧 <a href="mailto:info@agro365.es" class="text-[var(--color-agro-green-dark)] hover:underline font-semibold">info@agro365.es</a>
                    </p>
                    <p class="text-gray-600 text-sm mt-3">
                        Para más información sobre cómo tratamos tus datos, consulta nuestra
                        <a href="{{ route('privacy') }}" class="text-[var(--color-agro-green-dark)] hover:underline">Política de Privacidad</a>.
                    </p>
                </section>

            </div>

            <div class="mt-8 flex flex-wrap gap-4 justify-center text-sm">
                <a href="{{ route('aviso-legal') }}" class="text-[var(--color-agro-green-dark)] hover:underline">Aviso Legal</a>
                <span class="text-gray-400">•</span>
                <a href="{{ route('privacy') }}" class="text-[var(--color-agro-green-dark)] hover:underline">Política de Privacidad</a>
                <span class="text-gray-400">•</span>
                <a href="{{ route('terms') }}" class="text-[var(--color-agro-green-dark)] hover:underline">Términos y Condiciones</a>
            </div>
        </div>
    </div>

    <script type="application/ld+json">
    {
        "@@context": "https://schema.org",
        "@@type": "BreadcrumbList",
        "itemListElement": [{
            "@@type": "ListItem",
            "position": 1,
            "name": "Inicio",
            "item": "{{ url('/') }}"
        },{
            "@@type": "ListItem",
            "position": 2,
            "name": "Política de Cookies",
            "item": "{{ url()->current() }}"
        }]
    }
    </script>

    @include('partials.footer-seo')
    @include('partials.cookie-consent', ['loadsAnalytics' => false])
</body>
</html>
