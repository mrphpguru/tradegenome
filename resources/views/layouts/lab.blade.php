<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'TradeGenome Lab' }}</title>
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    @include('components.tg.head')
    @vite(['resources/css/lab.css', 'resources/js/lab.js'])
    @stack('lab-head')
</head>
<body class="lab">
    {{ $slot }}
</body>
</html>
