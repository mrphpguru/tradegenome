<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="description" content="TradeGenome - Professional Trading Management">

        <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('favicon.png') }}">

        <title>{{ $title ?? 'TradeGenome' }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @include('components.tg.head')
    </head>
    <body class="font-sans antialiased bg-gray-50">
        <div class="min-h-screen flex flex-col">
            <!-- Top Navigation Bar -->
            <nav class="bg-white border-b border-gray-200 shadow-sm sticky top-0 z-50">
                <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div class="flex justify-between items-center h-16">
                        <!-- Logo -->
                        <div class="flex items-center gap-3">
                            <button 
                                @click="sidebarOpen = !sidebarOpen"
                                class="p-2 text-gray-600 hover:bg-gray-100 rounded-lg transition"
                                title="Toggle sidebar"
                            >
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                                </svg>
                            </button>
                            <a href="{{ route('dashboard') }}" wire:navigate class="flex items-center gap-2 hover:opacity-80 transition">
                                <img src="{{ asset('favicon.png') }}" alt="TradeGenome" class="h-8 w-8">
                                <span class="font-bold text-lg text-primary-800 hidden sm:inline">TradeGenome</span>
                            </a>
                        </div>

                        <!-- Right Menu -->
                        <div class="flex items-center gap-4">
                            @php($sentinel = config('app_map.services.sentinel'))
                            @if ($sentinel)
                                {{-- back to Sentinel in the one app (config/app_map.json); on a plain http address, its own port --}}
                                <a id="tg-sentinel" href="{{ $sentinel['path'] }}" data-port="{{ $sentinel['port'] }}"
                                   class="px-3 py-2 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-100 transition">◉ Sentinel</a>
                                <script>
                                    (() => { const a = document.getElementById('tg-sentinel');
                                      if (location.protocol === 'http:') a.href = `http://${location.hostname}:${a.dataset.port}/`; })();
                                </script>
                            @endif
                            <button type="button" class="tg-theme-btn" id="tg-theme" aria-label="Switch dark or light"></button>
                            <script>
                                (() => { const b = document.getElementById('tg-theme'), r = document.documentElement;
                                  const show = () => { b.textContent = r.dataset.theme === 'light' ? '☾' : '☀'; };
                                  b.onclick = () => { r.dataset.theme = r.dataset.theme === 'light' ? 'dark' : 'light';
                                    try { localStorage.setItem('tg.theme', r.dataset.theme); } catch (e) {} show(); }; show(); })();
                            </script>
                            <!-- Notifications (Future) -->
                            <!-- <button class="p-2 text-gray-600 hover:bg-gray-100 rounded-lg">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                                </svg>
                            </button> -->

                            <!-- User Menu -->
                            <div x-data="{ profileOpen: false }" class="relative">
                                <button 
                                    @click="profileOpen = !profileOpen"
                                    class="flex items-center gap-2 px-3 py-2 rounded-lg hover:bg-gray-100 transition text-sm font-medium text-gray-700"
                                >
                                    <div class="w-8 h-8 bg-primary-600 rounded-full flex items-center justify-center text-white font-semibold">
                                        {{ substr(auth()->user()->name ?? 'U', 0, 1) }}
                                    </div>
                                    <span class="hidden sm:inline">{{ auth()->user()->name ?? 'User' }}</span>
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 14l-7 7m0 0l-7-7m7 7V3" />
                                    </svg>
                                </button>

                                <!-- Dropdown Menu -->
                                <div 
                                    x-show="profileOpen"
                                    @click.away="profileOpen = false"
                                    x-transition
                                    class="absolute right-0 mt-2 w-48 bg-white rounded-lg shadow-lg border border-gray-200 z-50"
                                >
                                    <div class="p-3 border-b border-gray-200">
                                        <p class="text-sm font-semibold text-gray-900">{{ auth()->user()->name ?? 'User' }}</p>
                                        <p class="text-xs text-gray-500">{{ auth()->user()->email ?? 'user@example.com' }}</p>
                                    </div>
                                    <a href="{{ route('profile') }}" wire:navigate class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 transition">Profile Settings</a>
                                    <form method="POST" action="{{ route('logout') }}">
                                        @csrf
                                        <button type="submit" class="w-full text-left px-4 py-2 text-sm text-red-600 hover:bg-red-50 transition">Logout</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </nav>

            <!-- Main Container -->
            <div class="flex flex-1">
                <!-- Sidebar -->
                <aside 
                    x-data="{ sidebarOpen: true }"
                    :class="sidebarOpen ? 'w-64' : 'w-0'"
                    class="bg-white border-r border-gray-200 shadow-sm transition-all duration-300 overflow-hidden"
                >
                    <nav class="p-4 space-y-2 mt-4">
                        <!-- Overview Section -->
                        <div class="px-3 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider mb-3">Overview</div>
                        <a 
                            href="{{ route('dashboard') }}" 
                            wire:navigate
                            class="flex items-center gap-3 px-3 py-2 rounded-lg transition {{ request()->routeIs('dashboard') ? 'bg-primary-50 text-primary-700 font-semibold' : 'text-gray-700 hover:bg-gray-50' }}"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-3m0 0l7-4 7 4M5 9v10a1 1 0 001 1h12a1 1 0 001-1V9m-9 16l4-4m0 0l4 4m-4-4V5" />
                            </svg>
                            <span>Dashboard</span>
                        </a>

                        <!-- Trading Section -->
                        <div class="px-3 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider mb-3 mt-6">Trading</div>
                        <a 
                            href="{{ route('strategies.index') }}" 
                            wire:navigate
                            class="flex items-center gap-3 px-3 py-2 rounded-lg transition {{ request()->routeIs('strategies.*') ? 'bg-primary-50 text-primary-700 font-semibold' : 'text-gray-700 hover:bg-gray-50' }}"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                            </svg>
                            <span>Strategies</span>
                        </a>

                        <a 
                            href="{{ route('executions.index') }}" 
                            wire:navigate
                            class="flex items-center gap-3 px-3 py-2 rounded-lg transition {{ request()->routeIs('executions.*') ? 'bg-primary-50 text-primary-700 font-semibold' : 'text-gray-700 hover:bg-gray-50' }}"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z" />
                            </svg>
                            <span>Executions</span>
                        </a>

                        <!-- Legacy Section -->
                        <div class="px-3 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider mb-3 mt-6">Legacy</div>
                        <a 
                            href="{{ route('trades.index') }}" 
                            wire:navigate
                            class="flex items-center gap-3 px-3 py-2 rounded-lg transition {{ request()->routeIs('trades.*') ? 'bg-primary-50 text-primary-700 font-semibold' : 'text-gray-700 hover:bg-gray-50' }}"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            <span>Trades (Legacy)</span>
                        </a>

                        <!-- Account Section -->
                        <div class="px-3 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider mb-3 mt-6">Account</div>
                        <a 
                            href="{{ route('profile') }}" 
                            wire:navigate
                            class="flex items-center gap-3 px-3 py-2 rounded-lg transition {{ request()->routeIs('profile') ? 'bg-primary-50 text-primary-700 font-semibold' : 'text-gray-700 hover:bg-gray-50' }}"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                            </svg>
                            <span>Profile</span>
                        </a>
                    </nav>
                </aside>

                <!-- Main Content Area -->
                <main class="flex-1 overflow-auto">
                    <!-- Page Header (if provided) -->
                    @if (isset($header))
                        <div class="bg-white border-b border-gray-200">
                            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
                                {{ $header }}
                            </div>
                        </div>
                    @endif

                    <!-- Page Content -->
                    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
                        {{ $slot }}
                    </div>
                </main>
            </div>
        </div>

        <!-- Alpine.js for interactivity -->
        <script>
            document.addEventListener('alpine:init', () => {
                console.log('Admin layout ready');
            });
        </script>
    </body>
</html>
