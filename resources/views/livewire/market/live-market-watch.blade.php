<div wire:poll.10s class="space-y-5">
    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Live Market Watch</h1>
            <p class="text-sm text-slate-500">Live quotes from Kotak — refreshes every 10s. Quotes are not stored.</p>
        </div>
        <span @class([
            'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
            'border border-emerald-200 bg-emerald-50 text-emerald-700' => $connected,
            'border border-amber-200 bg-amber-50 text-amber-700' => ! $connected,
        ])>
            <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $connected, 'bg-amber-500' => ! $connected])></span>
            {{ $connected ? 'Broker connected' : 'Broker not connected' }}
        </span>
    </div>

    {{-- Every instrument the warehouse captures — grouped, scrollable, config-driven.
         New underlyings in config('marketdata.capture.underlyings') appear here automatically. --}}
    <x-market.capture-tabs />

    @if ($error)
        <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700">{{ $error }}</div>
    @endif

    {{-- Indices (front-month futures as a spot proxy) --}}
    @if ($indices->isNotEmpty())
        <div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                @foreach ($indices as $index)
                    @php($q = $quoteMap[$index->id] ?? null)
                    @php($up = $q && $q->change > 0)
                    @php($down = $q && $q->change < 0)
                    <a href="{{ route('markets.detail', $index->name) }}" class="group rounded-xl border border-slate-200 bg-white px-4 py-3 transition hover:border-primary-300 hover:shadow-sm">
                        <div class="flex items-center justify-between gap-1">
                            <span class="text-xs font-medium uppercase tracking-wide text-slate-500 group-hover:text-primary-600">{{ $index->display_label }}</span>
                            <span class="rounded bg-slate-100 px-1 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-400" title="{{ $index->proxy_note }}">fut</span>
                        </div>
                        <div class="mt-1 text-lg font-semibold @if($up) text-emerald-600 @elseif($down) text-rose-600 @else text-slate-900 @endif">
                            {{ $q ? number_format($q->ltp, 2) : '—' }}
                        </div>
                        <div class="text-xs @if($up) text-emerald-600 @elseif($down) text-rose-600 @else text-slate-400 @endif">
                            @if ($q)
                                {{ $q->change > 0 ? '+' : '' }}{{ number_format($q->change, 2) }}
                                ({{ number_format($q->pctChange, 2) }}%)
                            @else
                                —
                            @endif
                        </div>
                        <div class="mt-1 text-[10px] font-medium text-primary-500 opacity-0 transition group-hover:opacity-100">Open cockpit ›</div>
                    </a>
                @endforeach
            </div>
            <p class="mt-1.5 text-xs text-slate-400">Index values shown via the front-month future (proxy) — true spot LTP arrives with the live websocket feed.</p>
        </div>
    @endif

    {{-- Add instrument --}}
    <div class="relative max-w-md">
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="Add instrument (search Kotak symbol or name)…"
            class="w-full rounded-lg border-slate-200 bg-white text-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
        @if ($results->isNotEmpty())
            <div class="absolute z-20 mt-1 w-full overflow-hidden rounded-lg border border-slate-200 bg-white shadow-lg">
                @foreach ($results as $r)
                    <button type="button" wire:click="add({{ $r->id }})"
                        class="flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-slate-50">
                        <span class="font-medium text-slate-800">{{ $r->symbol }}</span>
                        <span class="text-xs text-slate-400">{{ $r->exchange }}{{ $r->expiry_date ? ' · '.$r->expiry_date->format('d M y') : '' }}</span>
                    </button>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Watch table --}}
    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-100 text-sm">
            <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-2.5 font-medium">Instrument</th>
                    <th class="px-4 py-2.5 text-right font-medium">LTP</th>
                    <th class="px-4 py-2.5 text-right font-medium">Change</th>
                    <th class="px-4 py-2.5 text-right font-medium">Open</th>
                    <th class="px-4 py-2.5 text-right font-medium">High</th>
                    <th class="px-4 py-2.5 text-right font-medium">Low</th>
                    <th class="px-4 py-2.5 text-right font-medium">Close</th>
                    <th class="px-4 py-2.5 font-medium">Updated</th>
                    <th class="px-4 py-2.5"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
                @forelse ($instruments as $instrument)
                    @php($q = $quoteMap[$instrument->id] ?? null)
                    @php($up = $q && $q->change > 0)
                    @php($down = $q && $q->change < 0)
                    <tr class="hover:bg-slate-50/60">
                        <td class="px-4 py-2.5">
                            <div class="font-medium text-slate-900">{{ $instrument->symbol }}</div>
                            <div class="text-xs text-slate-400">{{ $instrument->exchange }}</div>
                        </td>
                        <td class="px-4 py-2.5 text-right font-semibold @if($up) text-emerald-600 @elseif($down) text-rose-600 @else text-slate-800 @endif">
                            {{ $q ? number_format($q->ltp, 2) : '—' }}
                        </td>
                        <td class="px-4 py-2.5 text-right @if($up) text-emerald-600 @elseif($down) text-rose-600 @else text-slate-500 @endif">
                            @if ($q)
                                {{ $q->change > 0 ? '+' : '' }}{{ number_format($q->change, 2) }}
                                <span class="text-xs">({{ number_format($q->pctChange, 2) }}%)</span>
                            @else — @endif
                        </td>
                        <td class="px-4 py-2.5 text-right text-slate-600">{{ $q ? number_format($q->open, 2) : '—' }}</td>
                        <td class="px-4 py-2.5 text-right text-slate-600">{{ $q ? number_format($q->high, 2) : '—' }}</td>
                        <td class="px-4 py-2.5 text-right text-slate-600">{{ $q ? number_format($q->low, 2) : '—' }}</td>
                        <td class="px-4 py-2.5 text-right text-slate-600">{{ $q ? number_format($q->close, 2) : '—' }}</td>
                        <td class="px-4 py-2.5 text-xs text-slate-400">{{ $q?->updatedAt }}</td>
                        <td class="px-4 py-2.5 text-right">
                            <button wire:click="remove({{ $instrument->id }})" class="text-slate-300 hover:text-rose-500" title="Remove">&times;</button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="px-4 py-10 text-center text-slate-500">Your watchlist is empty — search above to add instruments.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
