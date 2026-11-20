<div class="flex min-h-screen flex-col bg-slate-950" x-data="priceTerminal({ series: @js($series), volume: @js($volume) })">
    {{-- Top bar --}}
    <header class="sticky top-0 z-30 flex flex-wrap items-center justify-between gap-3 border-b border-slate-800 bg-slate-900 px-5 py-2.5">
        <div class="flex min-w-0 max-w-full items-center gap-5">
            <a href="{{ route('dashboard') }}" class="text-xs text-slate-400 hover:text-slate-200">← Admin</a>
            <span class="text-sm font-bold tracking-[0.25em] text-white">PRICE&nbsp;TERMINAL</span>
            <a href="{{ route('oi-terminal') }}" class="rounded-md bg-slate-800/70 px-3 py-1 text-xs font-medium text-slate-300 hover:bg-slate-700 hover:text-white">OI Terminal →</a>
        </div>

        {{-- Instrument search --}}
        <div class="relative w-72" x-data="{ open: false }" @click.outside="open = false">
            <input type="text" wire:model.live.debounce.300ms="query" @focus="open = true" @keydown="open = true"
                placeholder="Search instrument (e.g. RELIANCE, NIFTY)…"
                class="w-full rounded-md border border-slate-700 bg-slate-800 px-3 py-1.5 text-xs text-slate-100 placeholder-slate-500 focus:border-sky-500 focus:outline-none">
            @if ($results->isNotEmpty())
                <div x-show="open" class="absolute z-40 mt-1 max-h-80 w-full overflow-auto rounded-md border border-slate-700 bg-slate-900 shadow-xl">
                    @foreach ($results as $r)
                        <button wire:click="select({{ $r->id }})" @click="open = false"
                            class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-left text-xs hover:bg-slate-800">
                            <span class="font-semibold text-slate-100">{{ $r->symbol }}</span>
                            <span class="truncate text-[11px] text-slate-500">
                                {{ $r->exchange }}{{ $r->expiry_date ? ' · '.$r->expiry_date->format('d M') : '' }}{{ $r->strike_price ? ' · '.number_format((float) $r->strike_price).' '.$r->option_type : '' }}
                            </span>
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    </header>

    {{-- Instrument stat strip --}}
    <div class="flex flex-wrap items-end justify-between gap-4 border-b border-slate-800 bg-slate-900/50 px-5 py-3">
        <div class="flex items-end gap-5">
            <div>
                <div class="flex items-baseline gap-2">
                    <span class="font-mono text-lg font-bold tracking-wide text-white">{{ $meta['symbol'] ?? '—' }}</span>
                    <span class="text-[11px] uppercase tracking-wider text-slate-500">{{ $meta['exchange'] ?? '' }}</span>
                </div>
                <div class="text-[11px] text-slate-500">{{ $meta['name'] ?? 'Select an instrument' }}{{ ($meta['expiry'] ?? null) ? ' · exp '.$meta['expiry'] : '' }}</div>
            </div>

            @if (($meta['last'] ?? null) !== null)
                <div class="flex items-end gap-4">
                    <div>
                        <div class="font-mono text-2xl font-bold {{ ($meta['up'] ?? true) ? 'text-emerald-400' : 'text-rose-400' }}">
                            {{ number_format($meta['last'], 2) }}
                        </div>
                        <div class="font-mono text-xs {{ ($meta['up'] ?? true) ? 'text-emerald-400' : 'text-rose-400' }}">
                            {{ ($meta['change'] ?? 0) >= 0 ? '+' : '' }}{{ number_format($meta['change'] ?? 0, 2) }}
                            ({{ ($meta['pct'] ?? 0) >= 0 ? '+' : '' }}{{ number_format($meta['pct'] ?? 0, 2) }}%)
                        </div>
                    </div>
                    <dl class="grid grid-cols-3 gap-x-5 gap-y-0.5 font-mono text-[11px]">
                        <dt class="text-slate-500">H</dt><dd class="col-span-2 text-slate-200">{{ number_format($meta['high'] ?? 0, 2) }}</dd>
                        <dt class="text-slate-500">L</dt><dd class="col-span-2 text-slate-200">{{ number_format($meta['low'] ?? 0, 2) }}</dd>
                        <dt class="text-slate-500">Bars</dt><dd class="col-span-2 text-slate-200">{{ $meta['bars'] ?? 0 }}</dd>
                    </dl>
                </div>
            @endif
        </div>

        {{-- Timeframe + range controls --}}
        <div class="flex items-center gap-3">
            <div class="flex min-w-0 items-center gap-1 overflow-x-auto rounded-lg bg-slate-800/70 p-1">{{-- swipes inside the bar, never widens the page (F49) --}}
                @foreach ($timeframes as $tfValue => $tfLabel)
                    <button wire:click="setTimeframe('{{ $tfValue }}')" @class([
                        'rounded-md px-2.5 py-1 text-xs font-semibold transition',
                        'bg-white text-slate-900' => $timeframe === $tfValue,
                        'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $timeframe !== $tfValue,
                    ])>{{ $tfLabel }}</button>
                @endforeach
            </div>
            <div class="flex min-w-0 items-center gap-1 overflow-x-auto rounded-lg bg-slate-800/70 p-1">{{-- swipes inside the bar, never widens the page (F49) --}}
                @foreach ($ranges as $r)
                    <button wire:click="setRange('{{ $r }}')" @class([
                        'rounded-md px-2.5 py-1 text-xs font-semibold transition',
                        'bg-sky-500 text-white' => $range === $r,
                        'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $range !== $r,
                    ])>{{ $r }}</button>
                @endforeach
            </div>
        </div>
    </div>

    {{-- Chart --}}
    <div class="relative flex-1">
        @if ($error)
            <div class="absolute left-1/2 top-6 z-20 -translate-x-1/2 rounded-md border border-amber-700/50 bg-amber-950/70 px-4 py-2 text-xs text-amber-200">
                {{ $error }}
            </div>
        @endif

        {{-- Loading shimmer while Livewire fetches --}}
        <div wire:loading.flex wire:target="select,setTimeframe,setRange" class="absolute inset-0 z-10 items-center justify-center bg-slate-950/40">
            <span class="flex items-center gap-2 rounded-md bg-slate-800 px-3 py-1.5 text-xs text-slate-300">
                <span class="h-2 w-2 animate-pulse rounded-full bg-sky-400"></span> Loading candles…
            </span>
        </div>

        <div wire:ignore x-ref="chart" class="absolute inset-0"></div>
    </div>
</div>
