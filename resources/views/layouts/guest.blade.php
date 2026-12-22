<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-flux-appearance="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@if(isset($title)){{ $title }} - Agro365 @else Agro365 @endif</title>

    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700&display=swap" rel="stylesheet" />

    @livewireStyles
    @vite(['resources/css/app.css', 'resources/js/app.js'])

</head>
<body class="bg-agro-50 min-h-screen">
    <main class="min-h-screen flex items-center justify-center py-8 px-4" id="main-content">
        {{ $slot }}
    </main>

    <x-agro.toast />

    @include('partials.cookie-consent')
    @livewireScripts
    @fluxScripts
</body>
</html>
