<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('Verificación de Informe Oficial - Agro365') }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gradient-to-br from-gray-50 to-gray-100 min-h-screen">
    <div class="container mx-auto px-4 py-12">
        <div class="max-w-3xl mx-auto">
            {{-- Header --}}
            <div class="text-center mb-8">
                <h1 class="text-4xl font-bold text-gray-900 mb-2">{{ __('🔍 Verificación de Informe') }}</h1>
                <p class="text-gray-600">{{ __('Sistema de Verificación Pública - Agro365') }}</p>
            </div>

            @if($found)
                {{-- Informe Encontrado --}}
                <div class="bg-white rounded-2xl shadow-2xl p-8 mb-6">
                    {{-- Estado del Informe --}}
                    @php
                        $palette = match ($state) {
                            \App\Enums\ReportVerificationState::Authenticated => ['green', __('Firma autenticada con la clave del sistema e integridad del PDF comprobada')],
                            \App\Enums\ReportVerificationState::SignatureOnly => ['yellow', __('Firma autenticada; el archivo PDF no estaba disponible para comprobar su integridad')],
                            \App\Enums\ReportVerificationState::Limited => ['yellow', __('Solo se ha comprobado que el PDF coincide con el hash registrado; la firma de este documento histórico no puede comprobarse')],
                            \App\Enums\ReportVerificationState::Invalidated => ['red', __('Este informe ya no es válido')],
                            \App\Enums\ReportVerificationState::Unverifiable => ['red', __('Este informe no se ha podido verificar')],
                        };
                    @endphp
                    <div class="mb-6 p-6 bg-{{ $palette[0] }}-50 border-2 border-{{ $palette[0] }}-500 rounded-xl flex items-center">
                        <div>
                            <h2 class="text-2xl font-bold text-{{ $palette[0] }}-800">{{ $message }}</h2>
                            <p class="text-{{ $palette[0] }}-700">{{ $palette[1] }}</p>
                        </div>
                    </div>

                    {{-- Información del Informe --}}
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                        <div>
                            <h3 class="text-lg font-bold text-gray-900 mb-4">{{ __('Información del Informe') }}</h3>
                            <div class="space-y-3">
                                <div>
                                    <span class="text-sm font-semibold text-gray-600">{{ __('Tipo:') }}</span>
                                    <p class="text-gray-900">{{ $info['type'] }}</p>
                                </div>
                                <div>
                                    <span class="text-sm font-semibold text-gray-600">{{ __('Periodo:') }}</span>
                                    <p class="text-gray-900">{{ $info['period'] }}</p>
                                </div>
                                <div>
                                    <span class="text-sm font-semibold text-gray-600">{{ __('Generado:') }}</span>
                                    <p class="text-gray-900">{{ $info['generated_at'] }}</p>
                                </div>
                                <div>
                                    <span class="text-sm font-semibold text-gray-600">{{ __('Tamaño:') }}</span>
                                    <p class="text-gray-900">{{ $info['size'] }}</p>
                                </div>
                            </div>
                        </div>

                        <div>
                            <h3 class="text-lg font-bold text-gray-900 mb-4">{{ __('Titular de la Explotación') }}</h3>
                            <div class="space-y-3">
                                <div>
                                    <span class="text-sm font-semibold text-gray-600">{{ __('Nombre:') }}</span>
                                    <p class="text-gray-900">{{ $info['holder_name'] }}</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Firma Electrónica --}}
                    <div class="bg-gray-50 rounded-xl p-6">
                        <h3 class="text-lg font-bold text-gray-900 mb-4 flex items-center">
                            <svg class="w-6 h-6 mr-2 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
                            </svg>
                            {{ __('Datos de la firma') }}
                        </h3>
                        <div class="space-y-2 font-mono text-sm">
                            <div>
                                <span class="text-gray-600">{{ __('Hash:') }}</span>
                                <p class="text-gray-900 break-all">{{ $info['signature_hash'] }}</p>
                            </div>
                            <div>
                                <span class="text-gray-600">{{ __('Firmado:') }}</span>
                                <p class="text-gray-900">{{ $info['signed_at'] }}</p>
                            </div>
                            <div>
                                <span class="text-gray-600">{{ __('Verificaciones:') }}</span>
                                <p class="text-gray-900">{{ __(':count veces', ['count' => $info['verification_count']]) }}</p>
                            </div>
                        </div>
                    </div>

                    {{-- Metadata si es válido --}}
                    @if($info['statistics'])
                        <div class="mt-6 bg-blue-50 rounded-xl p-6">
                            <h3 class="text-lg font-bold text-gray-900 mb-4">{{ __('Estadísticas del Informe') }}</h3>
                            <p class="text-xs text-gray-500 mb-4">{{ __('Datos informativos: no forman parte de la comprobación de firma.') }}</p>
                            <div class="grid grid-cols-2 md:grid-cols-3 gap-4">
                                @foreach($info['statistics'] as $key => $value)
                                        <div>
                                            <span class="text-sm text-gray-600">{{ __(\App\Http\Controllers\ReportVerificationController::PUBLIC_STATISTICS[$key]) }}:</span>
                                            <p class="text-lg font-bold text-gray-900">{{ $value }}</p>
                                        </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>

                {{-- Información de la verificación --}}
                <div class="bg-white rounded-xl shadow-lg p-6">
                    <h3 class="text-lg font-bold text-gray-900 mb-3">{{ __('ℹ️ Información de la verificación') }}</h3>
                    @if($state === \App\Enums\ReportVerificationState::Authenticated)
                    <p class="text-sm text-gray-600 mb-2">{{ __('Este documento fue generado por Agro365 y firmado con la clave del sistema. La comprobación técnica no equivale a una firma electrónica cualificada ni a una certificación oficial.') }}</p>
                    @endif
                    <p class="text-sm text-gray-600">{{ __('Qué se ha comprobado en esta consulta:') }}</p>
                    <ul class="list-disc list-inside text-sm text-gray-600 mt-2 space-y-1">
                        @if($state->isCryptographic())
                            <li><strong>{{ __('Autenticidad de la firma:') }}</strong> {{ __('la firma coincide con los datos firmados y con la clave del sistema.') }}</li>
                        @else
                            <li><strong>{{ __('Autenticidad de la firma:') }}</strong> {{ __('no comprobada en este documento.') }}</li>
                        @endif
                        @if($state === \App\Enums\ReportVerificationState::Authenticated || $state === \App\Enums\ReportVerificationState::Limited)
                            <li><strong>{{ __('Integridad del PDF:') }}</strong> {{ __('el archivo coincide con el hash registrado en su emisión.') }}</li>
                        @else
                            <li><strong>{{ __('Integridad del PDF:') }}</strong> {{ __('no confirmada.') }}</li>
                        @endif
                    </ul>
                </div>

            @else
                {{-- Informe No Encontrado --}}
                <div class="bg-white rounded-2xl shadow-2xl p-8">
                    <div class="text-center">
                        <svg class="mx-auto h-16 w-16 text-red-500 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                        </svg>
                        <h2 class="text-2xl font-bold text-gray-900 mb-2">{{ __('Informe No Encontrado') }}</h2>
                        <p class="text-gray-600 mb-4">{{ $message }}</p>
                        <div class="bg-gray-100 rounded-lg p-4 inline-block">
                            <span class="text-sm text-gray-600">{{ __('Código buscado:') }}</span>
                            <p class="font-mono text-gray-900">{{ $code }}</p>
                        </div>
                    </div>
                </div>
            @endif

            {{-- Footer --}}
            <div class="mt-8 text-center text-sm text-gray-600">
                <p>{{ __('Sistema de Verificación Pública - Agro365') }}</p>
                <p>{{ now()->format('Y') }} © {{ __('Todos los derechos reservados') }}</p>
            </div>
        </div>
    </div>
</body>
</html>
