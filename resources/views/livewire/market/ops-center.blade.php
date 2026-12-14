<div wire:poll.30s class="space-y-5">
    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Market Data · Operations Center</h1>
            <p class="text-sm text-slate-500">One place to see whether the market-data pipeline is healthy and act on it. As of {{ $asOf->format('d M H:i') }} IST.</p>
        </div>
    </div>

    {{-- Status tiles --}}
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($tiles as $tile)
            @php
                $isLive = $tile['href'] !== null;
                $dot = match ($tile['status']) {
                    'ok' => 'bg-emerald-500', 'warn' => 'bg-amber-500', 'down' => 'bg-rose-500', default => 'bg-slate-300',
                };
                $statColor = match ($tile['status']) {
                    'ok' => 'text-emerald-700', 'warn' => 'text-amber-700', 'down' => 'text-rose-700', default => 'text-slate-400',
                };
            @endphp
            <a @if ($isLive) href="{{ $tile['href'] }}" wire:navigate @endif
                @class([
                    'group relative block rounded-xl border bg-white p-4 transition',
                    'border-slate-200 hover:border-primary-300 hover:shadow-sm' => $isLive,
                    'border-dashed border-slate-200 cursor-default' => ! $isLive,
                ])>
                <div class="flex items-start justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <span @class(['h-2 w-2 rounded-full', $dot, 'animate-pulse' => $tile['status'] === 'ok'])></span>
                        <span @class(['font-semibold', 'text-slate-900' => $isLive, 'text-slate-400' => ! $isLive])>{{ $tile['label'] }}</span>
                    </div>
                    @unless ($isLive)
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-400">Soon</span>
                    @endunless
                </div>
                <p class="mt-1.5 text-xs leading-relaxed text-slate-500">{{ $tile['desc'] }}</p>
                <div class="mt-3 flex items-center justify-between">
                    <span @class(['text-xs font-semibold tabular-nums', $statColor])>{{ $tile['stat'] }}</span>
                    @if ($isLive)
                        <span class="inline-flex items-center gap-1 text-xs font-medium text-primary-600 opacity-0 transition group-hover:opacity-100">
                            Open
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                        </span>
                    @endif
                </div>
            </a>
        @endforeach
    </div>

    {{-- Sentinel charts: state + the owner's one-click restart (mockup 116) --}}
    @livewire('market.sentinel-charts-card')

    {{-- Data explorers (raw warehouse inspection) --}}
    <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
        <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Data Explorers</div>
        <div class="mt-2 flex flex-wrap gap-2">
            <a href="{{ route('data.candles') }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50">Candles Data →</a>
            <a href="{{ route('data.captures') }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50">Captures Data →</a>
        </div>
    </div>
</div>
