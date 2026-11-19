<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('favicon.png') }}">

        <title>{{ config('app.name', 'TradeGenome') }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @include('components.tg.head')
    </head>
    <body class="h-full font-sans text-slate-900 antialiased bg-slate-50">
        <div class="grid min-h-screen lg:grid-cols-2">
            {{-- Marketing pane --}}
            <aside class="tg-auth-mesh relative hidden overflow-hidden bg-primary-900 text-white lg:flex lg:flex-col lg:justify-between lg:p-12 xl:p-16">
                <div class="relative z-10 flex items-center gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-white/10 backdrop-blur ring-1 ring-white/20">
                        <svg viewBox="0 0 24 24" fill="none" class="h-5 w-5 text-white" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M3 17l5-5 4 4 8-9" />
                            <path d="M14 7h6v6" />
                        </svg>
                    </div>
                    <span class="text-lg font-semibold tracking-tight">TradeGenome</span>
                </div>

                <div class="relative z-10 max-w-md space-y-6">
                    <h1 class="text-4xl font-semibold leading-tight tracking-tight">
                        Decode your edge.<br>
                        <span class="text-primary-200">Trade with intelligence.</span>
                    </h1>
                    <p class="text-base/7 text-primary-100/90">
                        AI-driven journaling, behavioral analytics, and strategy validation built for serious traders across MCX and global markets.
                    </p>

                    <ul class="space-y-3 pt-2">
                        @foreach (['Strategy backtesting on real history', 'Influencer call validation', 'Behavioral pattern detection'] as $point)
                            <li class="flex items-center gap-3 text-sm text-primary-100">
                                <span class="flex h-6 w-6 items-center justify-center rounded-full bg-white/10 ring-1 ring-white/20">
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5 text-primary-200">
                                        <path fill-rule="evenodd" d="M16.704 5.29a1 1 0 010 1.42l-7.5 7.5a1 1 0 01-1.42 0l-3.5-3.5a1 1 0 111.42-1.42L8.5 12.08l6.79-6.79a1 1 0 011.414 0z" clip-rule="evenodd" />
                                    </svg>
                                </span>
                                {{ $point }}
                            </li>
                        @endforeach
                    </ul>
                </div>

                <div class="relative z-10 flex items-center justify-between text-xs text-primary-200/80">
                    <span>&copy; {{ date('Y') }} TradeGenome. All rights reserved.</span>
                    <div class="flex gap-4">
                        <a href="#" class="hover:text-white">Privacy</a>
                        <a href="#" class="hover:text-white">Terms</a>
                    </div>
                </div>
            </aside>

            {{-- Form pane --}}
            <main class="relative flex min-h-screen flex-col justify-center px-6 py-10 sm:px-10 lg:px-16">
                <div class="absolute right-4 top-4 flex items-center gap-1 sm:right-6 sm:top-6">
                    @include('components.tg.header-links', ['label' => true])
                </div>
                <div class="mx-auto w-full max-w-md">
                    <div class="lg:hidden mb-8 flex items-center gap-3">
                        <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-primary-600 text-white">
                            <svg viewBox="0 0 24 24" fill="none" class="h-5 w-5" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3 17l5-5 4 4 8-9" />
                                <path d="M14 7h6v6" />
                            </svg>
                        </div>
                        <span class="text-lg font-semibold tracking-tight text-slate-900">TradeGenome</span>
                    </div>

                    {{ $slot }}
                </div>
            </main>
        </div>
    </body>
</html>
