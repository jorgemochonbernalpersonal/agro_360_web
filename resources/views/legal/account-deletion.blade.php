<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">

    <!-- SEO Meta Tags -->
    <title>Eliminación de Cuenta - Agro365 | Software de Gestión Agrícola</title>
    <meta name="description" content="Cómo eliminar tu cuenta de Agro365 y cómo solicitar la supresión de tus datos.">
    <meta name="robots" content="index, follow">
    <meta name="author" content="Agro365">

    <!-- Canonical URL -->
    <link rel="canonical" href="{{ url()->current() }}">

    <!-- Open Graph -->
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:title" content="Eliminación de Cuenta - Agro365">
    <meta property="og:description" content="Solicita la eliminación de tu cuenta y datos en Agro365.">
    <meta property="og:image" content="{{ asset('images/logo.png') }}">
    <meta property="og:locale" content="es_ES">
    <meta property="og:site_name" content="Agro365">

    <!-- Favicon -->
    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">

    @vite(['resources/css/app.css'])
</head>
<body class="bg-gray-50">
    <div class="min-h-screen py-12 px-4 sm:px-6 lg:px-8">
        <div class="max-w-4xl mx-auto">
            <!-- Header -->
            <div class="mb-8">
                <a href="{{ url('/') }}" class="inline-flex items-center text-[var(--color-agro-green-dark)] hover:text-[var(--color-agro-green)] mb-4">
                    <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                    </svg>
                    Volver a Inicio
                </a>
                <h1 class="text-4xl font-bold text-gray-900">{{ __('Eliminación de Cuenta') }}</h1>
                <p class="mt-2 text-gray-600">{{ __('Agro365 - Software de Gestión Agrícola') }}</p>
            </div>

            <div class="bg-white rounded-lg shadow-sm p-8 space-y-8">

                <section>
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('1. Cómo eliminar tu cuenta desde la aplicación móvil') }}</h2>
                    <ol class="list-decimal list-inside space-y-2 text-gray-700 ml-4 mb-4">
                        <li>{{ __('Abre la aplicación de Agro365 e inicia sesión.') }}</li>
                        <li>{{ __('Entra en los ajustes de tu perfil y pulsa «Eliminar cuenta».') }}</li>
                        <li>{{ __('Introduce tu contraseña actual y confirma.') }}</li>
                    </ol>
                    <p class="text-gray-700 leading-relaxed mb-4">{{ __('Si entraste con Google o Apple y no tienes contraseña, créala con «Recuperar contraseña» o escríbenos.') }}</p>
                    <p class="text-gray-700 leading-relaxed mb-4">{{ __('Si tu cuenta no contiene documentación, actividad ni vinculaciones que haya que conservar, se elimina en ese momento, se cierran sus sesiones de la aplicación y no se puede recuperar.') }}</p>
                </section>

                <section>
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('2. Cuando la cuenta no puede eliminarse automáticamente') }}</h2>
                    <p class="text-gray-700 leading-relaxed mb-4">{{ __('Si la cuenta contiene alguno de estos elementos, no se elimina ni se modifica, sigue activa y la aplicación te lo indica:') }}</p>
                    <ul class="list-disc list-inside space-y-2 text-gray-700 ml-4 mb-4">
                        <li>{{ __('Facturas, albaranes, rectificativas, cobros, pagos o series de numeración.') }}</li>
                        <li>{{ __('Actividad de campo o de bodega, existencias y sus movimientos, u otros datos de negocio.') }}</li>
                        <li>{{ __('Vinculaciones de una organización con otras cuentas.') }}</li>
                    </ul>
                    <p class="text-gray-700 leading-relaxed mb-4">{{ __('Eliminar tu cuenta no destruye la documentación económica.') }}</p>
                </section>

                <section>
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('3. Cómo solicitar la supresión de tus datos') }}</h2>
                    <p class="text-gray-700 leading-relaxed mb-4">
                        {{ __('Escribe a este correo con el asunto «Solicitud de supresión de datos», desde la dirección asociada a tu cuenta:') }}
                        <a href="mailto:{{ config('app.legal_contact_email') }}" class="text-[var(--color-agro-green-dark)] font-semibold hover:underline">{{ config('app.legal_contact_email') }}</a>
                    </p>
                    <p class="text-gray-700 leading-relaxed mb-4">{{ __('Una persona revisará la solicitud, comprobará tu identidad, determinará qué datos pueden suprimirse y cuáles deben conservarse, y te comunicará la respuesta. No es un proceso automático.') }}</p>
                </section>

                <section>
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('4. Tus derechos (RGPD)') }}</h2>
                    <p class="text-gray-700 leading-relaxed mb-4">{{ __('Conforme al Reglamento General de Protección de Datos (UE) 2016/679, tienes derecho a:') }}</p>
                    <ul class="list-disc list-inside space-y-2 text-gray-700 ml-4">
                        <li><strong>{{ __('Acceso:') }}</strong> solicitar una copia de tus datos personales.</li>
                        <li><strong>{{ __('Rectificación:') }}</strong> corregir datos inexactos o incompletos.</li>
                        <li><strong>{{ __('Supresión:') }}</strong> solicitar la eliminación de tus datos (derecho al olvido).</li>
                        <li><strong>{{ __('Portabilidad:') }}</strong> recibir tus datos en un formato estructurado y legible.</li>
                        <li><strong>{{ __('Oposición:') }}</strong> oponerte al tratamiento de tus datos.</li>
                        <li><strong>{{ __('Limitación:') }}</strong> solicitar la restricción del tratamiento.</li>
                    </ul>
                    <p class="text-gray-700 leading-relaxed mt-4">
                        Para ejercer cualquiera de estos derechos, contacta con nosotros en
                        <a href="mailto:{{ config('app.legal_contact_email') }}" class="text-[var(--color-agro-green-dark)] font-semibold hover:underline">{{ config('app.legal_contact_email') }}</a>.
                    </p>
                </section>

                <section class="border-t border-gray-200 pt-6">
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">{{ __('5. Contacto') }}</h2>
                    <ul class="space-y-2 text-gray-700">
                        <li><strong>{{ __('Email:') }}</strong> <a href="mailto:{{ config('app.legal_contact_email') }}" class="text-[var(--color-agro-green-dark)] hover:underline">{{ config('app.legal_contact_email') }}</a></li>
                        <li><strong>{{ __('Aplicación:') }}</strong> Agro365</li>
                        <li><strong>{{ __('Desarrollador:') }}</strong> Agro365</li>
                    </ul>
                    <p class="text-gray-500 text-sm mt-4">{{ __('Última actualización: diciembre 2026') }}</p>
                </section>

            </div>

            <!-- Footer links -->
            <div class="mt-8 flex flex-wrap gap-4 text-sm text-gray-500">
                <a href="{{ route('privacy') }}" class="hover:text-gray-700 hover:underline">Política de Privacidad</a>
                <a href="{{ route('terms') }}" class="hover:text-gray-700 hover:underline">Términos y Condiciones</a>
                <a href="{{ route('cookies') }}" class="hover:text-gray-700 hover:underline">Política de Cookies</a>
                <a href="{{ route('aviso-legal') }}" class="hover:text-gray-700 hover:underline">Aviso Legal</a>
            </div>
        </div>
    </div>
</body>
</html>
