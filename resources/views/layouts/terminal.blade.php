<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'OI Terminal — TradeGenome' }}</title>
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <x-tg.head />{{-- the design tokens, fonts and theme (docs/DESIGN_SYSTEM.md F49): the terminal is a dark panel in both themes --}}
</head>
<body class="h-full bg-slate-950 font-sans text-[13px] text-slate-200 antialiased">
    {{ $slot }}
    @stack('scripts')
</body>
</html>
