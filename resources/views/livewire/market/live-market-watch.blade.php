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

    @if ($error)
        <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700">{{ $error }}</div>
    @endif

    {{-- Segment switcher — Indices / Commodities / Stocks, entirely config-driven. Clicking a tab
         swaps the cards below to that segment; new segments/instruments appear automatically. --}}
    @if (count($segments) > 0)
        <div class="rounded-xl border border-slate-200 bg-white">
            <div class="tg-no-scrollbar flex items-center gap-1 overflow-x-auto p-2">
                @foreach ($segments as $seg)
                    <button type="button" wire:click="setSegment('{{ $seg }}')" wire:loading.attr="disabled" wire:target="setSegment"
                        @class([
                            'shrink-0 cursor-pointer rounded-lg px-4 py-1.5 text-sm font-semibold transition',
                            'bg-primary-600 text-white shadow-sm' => $seg === $activeSegment,
                            'text-slate-600 hover:bg-slate-100' => $seg !== $activeSegment,
                        ])>{{ $seg }}</button>
                @endforeach
            </div>
        </div>

        {{-- Cards for the active segment. Loader overlay while a switch is in flight. --}}
        <div class="relative">
            <div wire:loading.flex wire:target="setSegment" class="absolute inset-0 z-10 items-center justify-center rounded-xl bg-white/60 backdrop-blur-[1px]">
                <svg class="h-6 w-6 animate-spin text-primary-500" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                    <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.4 0 0 5.4 0 12h4z"/>
                </svg>
            </div>
            <div class="grid grid-cols-2 gap-3 transition sm:grid-cols-3 lg:grid-cols-6" wire:loading.class="opacity-40 pointer-events-none" wire:target="setSegment">
                @forelse ($cards as $card)
                    @php($up = $card['changePct'] !== null && $card['changePct'] > 0)
                    @php($down = $card['changePct'] !== null && $card['changePct'] < 0)
                    <a href="{{ route('markets.detail', $card['name']) }}" wire:navigate
                       class="group rounded-xl border border-slate-200 bg-white px-4 py-3 transition hover:border-primary-300 hover:shadow-sm">
                        <div class="flex items-center justify-between gap-1">
                            <span class="truncate text-xs font-semibold uppercase tracking-wide text-slate-500 group-hover:text-primary-600">{{ $card['name'] }}</span>
                            @if ($card['fresh'])
                                <span class="relative flex h-1.5 w-1.5" title="Live capture">
                                    <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75"></span>
                                    <span class="relative inline-flex h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                </span>
                            @endif
                        </div>
                        <div class="mt-1 text-lg font-semibold @if($up) text-emerald-600 @elseif($down) text-rose-600 @else text-slate-900 @endif">
                            {{ $card['price'] !== null ? number_format($card['price'], 2) : '—' }}
                        </div>
                        <div class="text-xs @if($up) text-emerald-600 @elseif($down) text-rose-600 @else text-slate-400 @endif">
                            {{ $card['changePct'] !== null ? ($up ? '+' : '').number_format($card['changePct'], 2).'%' : '—' }}
                        </div>
                        <div class="mt-1 text-[10px] font-medium text-primary-500 opacity-0 transition group-hover:opacity-100">Open detail ›</div>
                    </a>
                @empty
                    <div class="col-span-full rounded-xl border border-dashed border-slate-200 bg-white px-4 py-8 text-center text-sm text-slate-400">
                        Nothing captured in this segment yet.
                    </div>
                @endforelse
            </div>
            <p class="mt-1.5 text-xs text-slate-400">Prices are the latest captured front-month future for each instrument. Click a card to open its detail page.</p>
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
