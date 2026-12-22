@extends('layouts.tools')

@section('title', 'Confirmar las alertas de mildiu y oídio')
@section('description', 'Confirmar la suscripción a las alertas de mildiu y oídio de Agro365.')
@section('breadcrumb', 'Confirmar alertas')

@push('schema')
    <meta name="robots" content="noindex">
@endpush

@section('content')
    <div class="max-w-2xl bg-white rounded-2xl border border-gray-200 shadow-sm p-8">
        @if ($state === 'pending')
            <h1 class="text-3xl font-bold text-[var(--color-agro-green-dark)] mb-3">Confirma tu suscripción</h1>
            <p class="text-gray-700 mb-6">Pulsa el botón para recibir un aviso gratuito por email cuando el riesgo de mildiu u oídio sea alto en tu municipio.</p>
            <form method="POST" action="{{ route('tools.disease-alerts.confirm.store', $token) }}" class="mb-6">
                @csrf
                <button type="submit" class="px-6 py-3 rounded-lg bg-[var(--color-agro-green-dark)] text-white font-semibold">Confirmar suscripción</button>
            </form>
        @elseif ($state === 'confirmed')
            <h1 class="text-3xl font-bold text-[var(--color-agro-green-dark)] mb-3">Suscripción confirmada</h1>
            <p class="text-gray-700 mb-6">Ya recibirás un aviso gratuito por email cuando el riesgo de mildiu u oídio sea alto en tu municipio.</p>
        @else
            <h1 class="text-3xl font-bold text-[var(--color-agro-green-dark)] mb-3">Enlace caducado</h1>
            <p class="text-gray-700 mb-6">Este enlace de confirmación ya no es válido. Vuelve a apuntarte para recibir uno nuevo.</p>
        @endif
        <a href="{{ route('tools.show', 'alertas-mildiu-oidio') }}" class="text-[var(--color-agro-green-dark)] font-semibold hover:underline">Volver a las alertas</a>
    </div>
@endsection
