<x-app-layout>
    <div class="space-y-6">
        {{-- Header --}}
        <div>
            <nav class="flex items-center gap-2 text-xs text-slate-500">
                <a href="{{ route('strategies.index') }}" wire:navigate class="hover:text-slate-700">Strategies</a>
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                <span class="font-medium text-slate-700">{{ $strategy->name }}</span>
            </nav>

            <div class="mt-3 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="space-y-2">
                    @php
                        $strategy->load('versions');
                        $active = $strategy->versions->firstWhere('is_active', true);
                    @endphp
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">{{ $strategy->name }}</h1>
                        @if ($active)
                            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-100">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                v{{ $active->version_number }}
                            </span>
                            @if ($active->timeframe)
                                <span class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600">{{ $active->timeframe }}</span>
                            @endif
                        @else
                            <span class="inline-flex items-center rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-700 ring-1 ring-amber-100">no active version</span>
                        @endif
                    </div>
                    @if ($strategy->description)
                        <p class="max-w-2xl text-sm text-slate-500">{{ $strategy->description }}</p>
                    @endif
                </div>
                <a href="{{ route('strategies.index') }}" wire:navigate class="inline-flex items-center gap-2 self-start rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400"><path fill-rule="evenodd" d="M9.707 16.707a1 1 0 01-1.414 0l-6-6a1 1 0 010-1.414l6-6a1 1 0 011.414 1.414L5.414 9H17a1 1 0 110 2H5.414l4.293 4.293a1 1 0 010 1.414z" clip-rule="evenodd"/></svg>
                    Back to strategies
                </a>
            </div>
        </div>

        @if (session('status'))
            <div class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                <span>{{ session('status') }}</span>
            </div>
        @endif

        @livewire('strategies.strategy-intelligence-workspace', ['strategy' => $strategy], key('si1-' . $strategy->id))
    </div>
</x-app-layout>
