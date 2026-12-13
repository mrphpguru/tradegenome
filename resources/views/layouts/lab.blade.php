<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'TradeGenome Lab' }}</title>
    <link rel="canonical" href="{{ isset($og) ? $og['url'] : url()->current() }}">
    @isset($og)
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="TradeGenome Lab">
        <meta property="og:title" content="{{ $og['title'] }}">
        <meta property="og:description" content="{{ $og['description'] }}">
        <meta name="description" content="{{ $og['description'] }}">
        <meta property="og:url" content="{{ $og['url'] }}">
        @if ($og['image'])
            <meta property="og:image" content="{{ $og['image'] }}">
            <meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">
            <meta name="twitter:card" content="summary_large_image">
        @endif
    @endisset
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    @include('components.tg.head')
    @vite(['resources/css/lab.css', 'resources/js/lab.js'])
    @stack('lab-head')
</head>
<body class="lab">
    {{ $slot }}
</body>
</html>
