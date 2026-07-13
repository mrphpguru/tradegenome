<div class="space-y-6"
     x-data
     x-on:strikes-inspected.window="requestAnimationFrame(() => document.getElementById('strike-detail')?.scrollIntoView({ behavior: 'smooth', block: 'start' }))">

    @php
        $latest = $stats['latest'];
        $latestAge = $latest ? (int) round(abs($latest->diffInSeconds(now()))) : null;
        $latestFresh = $latestAge !== null && $latestAge < 300;
        $fmtAge = function ($s) {
            if ($s === null) return '—';
            if ($s < 90) return $s.'s';
            if ($s < 5400) return floor($s / 60).'m';
            if ($s < 172800) return floor($s / 3600).'h';
            return floor($s / 86400).'d';
        };
        $providerChip = fn ($src) => match ($src) {
            'kotak'    => 'bg-primary-50 text-primary-700 ring-primary-200',
            'smartapi' => 'bg-sky-50 text-sky-700 ring-sky-200',
            'bhavcopy' => 'bg-violet-50 text-violet-700 ring-violet-200',
            default    => 'bg-slate-100 text-slate-600 ring-slate-200',
        };
        $statusDot = fn ($st) => match ($st) {
            'ok'      => 'bg-emerald-500',
            'partial' => 'bg-amber-500',
            'failed'  => 'bg-rose-500',
            default   => 'bg-slate-400',
        };
        $statusText = fn ($st) => match ($st) {
            'ok'      => 'text-emerald-700',
            'partial' => 'text-amber-700',
            'failed'  => 'text-rose-700',
            default   => 'text-slate-600',
        };
    @endphp

    {{-- Header --}}
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Captures Data</h1>
            <p class="mt-1 max-w-2xl text-sm text-slate-500">
                Raw option-chain snapshots in the warehouse — filter and drill into any capture's strike grid.
                The <span class="font-medium text-slate-700">source</span> chip shows which provider filled each one.
            </p>
        </div>
        @if ($latest)
            <div class="inline-flex items-center gap-2 rounded-full border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm">
                <span class="relative flex h-2 w-2">
                    @if ($latestFresh)
                        <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75"></span>
                    @endif
                    <span class="relative inline-flex h-2 w-2 rounded-full {{ $latestFresh ? 'bg-emerald-500' : 'bg-slate-400' }}"></span>
                </span>
                Latest capture {{ $fmtAge($latestAge) }} ago
            </div>
        @endif
    </div>

    {{-- KPI summary --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <x-stat-card label="Matched" :value="number_format($stats['matched'])" tone="accent"
                     :meta="'of '.number_format($stats['total']).' in warehouse'">
            <x-slot:icon>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="h-5 w-5">
                    <ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.66 3.58 3 8 3s8-1.34 8-3V5M4 11v6c0 1.66 3.58 3 8 3s8-1.34 8-3v-6"/>
                </svg>
            </x-slot:icon>
        </x-stat-card>

        <x-stat-card label="Underlyings" :value="$stats['underlyings']" meta="instruments in view">
            <x-slot:icon>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" class="h-5 w-5">
                    <path d="M4 20V10M10 20V4M16 20v-6M22 20H2"/>
                </svg>
            </x-slot:icon>
        </x-stat-card>

        <x-stat-card label="Providers" :value="$stats['providers']" :meta="$sources->filter()->join(' · ') ?: '—'">
            <x-slot:icon>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5">
                    <rect x="3" y="4" width="18" height="7" rx="1.5"/><rect x="3" y="13" width="18" height="7" rx="1.5"/><path d="M7 7.5h.01M7 16.5h.01"/>
                </svg>
            </x-slot:icon>
        </x-stat-card>

        <x-stat-card label="Latest capture" :value="$fmtAge($latestAge)" :tone="$latestFresh ? 'success' : 'default'"
                     :meta="$latest ? $latest->timezone('Asia/Kolkata')->format('d M · H:i').' IST' : 'no captures'">
            <x-slot:icon>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5">
                    <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>
                </svg>
            </x-slot:icon>
        </x-stat-card>
    </div>

    {{-- Filters --}}
    <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="mb-3 flex items-center justify-between">
            <span class="inline-flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-500">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-3.5 w-3.5">
                    <path d="M4 5h16M7 12h10M10 19h4"/>
                </svg>
                Filters
            </span>
            @if ($this->hasFilters())
                <button type="button" wire:click="clearFilters"
                        class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-medium text-slate-500 transition hover:bg-slate-100 hover:text-slate-700">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="h-3.5 w-3.5"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    Clear all
                </button>
            @endif
        </div>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
            @php
                $selectClass = 'mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500';
                $labelClass = 'text-[11px] font-medium uppercase tracking-wide text-slate-400';
            @endphp
            <label class="block">
                <span class="{{ $labelClass }}">Underlying</span>
                <select wire:model.live="underlying" class="{{ $selectClass }}">
                    <option value="">All</option>
                    @foreach ($underlyings as $u)<option value="{{ $u }}">{{ $u }}</option>@endforeach
                </select>
            </label>
            <label class="block">
                <span class="{{ $labelClass }}">Source</span>
                <select wire:model.live="source" class="{{ $selectClass }}">
                    <option value="">All</option>
                    @foreach ($sources as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
                </select>
            </label>
            <label class="block">
                <span class="{{ $labelClass }}">Status</span>
                <select wire:model.live="status" class="{{ $selectClass }}">
                    <option value="">All</option>
                    @foreach ($statuses as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
                </select>
            </label>
            <label class="block">
                <span class="{{ $labelClass }}">Exchange</span>
                <select wire:model.live="exchange" class="{{ $selectClass }}">
                    <option value="">All</option>
                    @foreach ($exchanges as $e)<option value="{{ $e }}">{{ $e }}</option>@endforeach
                </select>
            </label>
            <label class="block">
                <span class="{{ $labelClass }}">From (IST)</span>
                <input type="date" wire:model.live="from" class="{{ $selectClass }}">
            </label>
            <label class="block">
                <span class="{{ $labelClass }}">To (IST)</span>
                <input type="date" wire:model.live="to" class="{{ $selectClass }}">
            </label>
        </div>
    </div>

    {{-- Captures table --}}
    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50/80 text-[11px] uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="px-4 py-3 font-semibold">Captured (IST)</th>
                        <th class="px-4 py-3 font-semibold">Underlying</th>
                        <th class="hidden px-4 py-3 font-semibold sm:table-cell">Exchange</th>
                        <th class="px-4 py-3 font-semibold">Source</th>
                        <th class="px-4 py-3 font-semibold">Status</th>
                        <th class="hidden px-4 py-3 text-right font-semibold lg:table-cell">Legs</th>
                        <th class="px-4 py-3 text-right font-semibold">Strikes</th>
                        <th class="hidden px-4 py-3 text-right font-semibold md:table-cell">Future</th>
                        <th class="hidden px-4 py-3 text-right font-semibold md:table-cell">ATM</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($captures as $c)
                        @php $isSel = $selected?->id === $c->id; @endphp
                        <tr wire:key="cap-{{ $c->id }}" wire:click="inspect({{ $c->id }})"
                            @class([
                                'group cursor-pointer transition-colors',
                                'bg-primary-50/60 hover:bg-primary-50' => $isSel,
                                'hover:bg-slate-50' => ! $isSel,
                            ])>
                            <td class="px-4 py-2.5 whitespace-nowrap">
                                <div class="font-medium text-slate-800">{{ $c->captured_at->timezone('Asia/Kolkata')->format('d M · H:i') }}</div>
                                <div class="text-[11px] text-slate-400">{{ $c->captured_at->diffForHumans(now(), ['short' => true]) }}</div>
                            </td>
                            <td class="px-4 py-2.5">
                                <div class="font-semibold text-slate-900">{{ $c->underlying }}</div>
                                <div class="text-[11px] text-slate-400">exp {{ $c->expiry_date->format('d M') }}</div>
                            </td>
                            <td class="hidden px-4 py-2.5 text-slate-500 sm:table-cell">{{ $c->exchange }}</td>
                            <td class="px-4 py-2.5">
                                <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $providerChip($c->source) }}">{{ $c->source }}</span>
                            </td>
                            <td class="px-4 py-2.5">
                                <span class="inline-flex items-center gap-1.5 text-xs font-semibold {{ $statusText($c->status) }}">
                                    <span class="h-1.5 w-1.5 rounded-full {{ $statusDot($c->status) }}"></span>
                                    {{ $c->status }}
                                </span>
                            </td>
                            <td class="hidden px-4 py-2.5 text-right tabular-nums text-slate-500 lg:table-cell">{{ number_format($c->leg_count) }}</td>
                            <td class="px-4 py-2.5 text-right">
                                <span class="inline-flex min-w-[2.5rem] justify-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-semibold tabular-nums text-slate-700 group-hover:bg-white">{{ number_format($c->strikes_count) }}</span>
                            </td>
                            <td class="hidden px-4 py-2.5 text-right tabular-nums text-slate-500 md:table-cell">{{ $c->future_ref !== null ? number_format((float) $c->future_ref, 2) : '—' }}</td>
                            <td class="hidden px-4 py-2.5 text-right tabular-nums text-slate-500 md:table-cell">{{ $c->atm_strike !== null ? number_format((float) $c->atm_strike, 2) : '—' }}</td>
                            <td class="px-4 py-2.5 text-right">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                     @class(['h-4 w-4 transition-transform', 'rotate-90 text-primary-600' => $isSel, 'text-slate-300 group-hover:text-slate-500' => ! $isSel])>
                                    <path d="m9 18 6-6-6-6"/>
                                </svg>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="p-0">
                                <x-empty-state
                                    title="No captures found"
                                    :description="$this->hasFilters() ? 'No snapshots match these filters. Try widening the date range or clearing filters.' : 'The warehouse has no option-chain captures yet.'">
                                    @if ($this->hasFilters())
                                        <x-slot:action>
                                            <button type="button" wire:click="clearFilters"
                                                    class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-3 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700">
                                                Clear filters
                                            </button>
                                        </x-slot:action>
                                    @endif
                                </x-empty-state>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($captures->hasPages())
            <div class="border-t border-slate-100 px-4 py-3">{{ $captures->links() }}</div>
        @endif
    </div>

    {{-- Strike-grid detail: option-chain OI profile --}}
    @if ($selected !== null && $detail !== null)
        <div id="strike-detail" wire:key="detail-{{ $selected->id }}"
             class="scroll-mt-20 overflow-hidden rounded-2xl border border-primary-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/60 px-4 py-3">
                <h2 class="text-sm font-semibold text-slate-900">
                    {{ $selected->underlying }} · {{ $selected->captured_at->timezone('Asia/Kolkata')->format('d M H:i') }} IST
                    <span class="font-normal text-slate-500">· {{ $selected->source }} · expiry {{ $selected->expiry_date->format('d M') }} · {{ count($detail['rows']) }} strikes</span>
                </h2>
                <button type="button" wire:click="closeDetail" class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold text-slate-500 transition hover:bg-slate-200/60 hover:text-slate-700">Close ✕</button>
            </div>

            {{-- Summary strip --}}
            <div class="grid grid-cols-2 gap-3 border-b border-slate-100 px-4 py-3 sm:grid-cols-3 lg:grid-cols-6">
                @php
                    $tiles = [
                        ['label' => 'ATM', 'value' => $detail['atm'] !== null ? number_format($detail['atm'], 2) : '—', 'tone' => 'text-amber-700'],
                        ['label' => 'PCR (OI)', 'value' => $detail['pcr'] !== null ? number_format($detail['pcr'], 2) : '—', 'tone' => 'text-slate-900'],
                        ['label' => 'Total CE OI', 'value' => number_format($detail['totalCe']), 'tone' => 'text-rose-700'],
                        ['label' => 'Total PE OI', 'value' => number_format($detail['totalPe']), 'tone' => 'text-emerald-700'],
                        ['label' => 'Resistance · max CE', 'value' => number_format($detail['maxCeStrike'], 2), 'tone' => 'text-rose-700'],
                        ['label' => 'Support · max PE', 'value' => number_format($detail['maxPeStrike'], 2), 'tone' => 'text-emerald-700'],
                    ];
                @endphp
                @foreach ($tiles as $t)
                    <div class="rounded-xl bg-slate-50 px-3 py-2">
                        <div class="text-[11px] uppercase tracking-wide text-slate-400">{{ $t['label'] }}</div>
                        <div class="mt-0.5 text-sm font-semibold tabular-nums {{ $t['tone'] }}">{{ $t['value'] }}</div>
                    </div>
                @endforeach
            </div>

            {{-- OI profile: CE walls grow from the strike leftward (red), PE rightward (green) --}}
            <div class="overflow-x-auto">
                <table class="w-full text-xs tabular-nums">
                    <thead class="border-b border-slate-100 text-[11px] uppercase tracking-wide text-slate-400">
                        <tr>
                            <th class="px-3 py-2 text-right font-medium">CE vol</th>
                            <th class="px-3 py-2 text-right font-medium">CE LTP</th>
                            <th class="px-3 py-2 text-right font-medium">CE OI</th>
                            <th class="px-3 py-2 text-center font-medium">Strike</th>
                            <th class="px-3 py-2 text-left font-medium">PE OI</th>
                            <th class="px-3 py-2 text-left font-medium">PE LTP</th>
                            <th class="px-3 py-2 text-left font-medium">PE vol</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-50">
                        @foreach ($detail['rows'] as $r)
                            <tr @class(['hover:bg-slate-50/70', 'bg-amber-50/50' => $r['is_atm']])>
                                <td class="px-3 py-1 text-right text-slate-400">{{ $r['ce_volume'] ? number_format($r['ce_volume']) : '·' }}</td>
                                <td class="px-3 py-1 text-right text-slate-500">{{ $r['ce_ltp'] !== null ? number_format((float) $r['ce_ltp'], 2) : '—' }}</td>
                                <td class="relative px-3 py-1 text-right">
                                    <div class="absolute inset-y-1 right-0 rounded-l-sm bg-rose-400/25" style="width: {{ $r['ce_pct'] }}%"></div>
                                    <span class="relative font-medium {{ $r['is_max_ce'] ? 'text-rose-700 font-bold' : 'text-slate-700' }}">{{ number_format($r['ce_oi']) }}</span>
                                </td>
                                <td class="px-3 py-1 text-center font-semibold {{ $r['is_atm'] ? 'text-amber-700' : 'text-slate-900' }}">
                                    {{ number_format($r['strike'], 2) }}
                                    @if ($r['is_atm'])<span class="ml-1 rounded bg-amber-100 px-1 text-[9px] font-bold text-amber-700 align-middle">ATM</span>@endif
                                </td>
                                <td class="relative px-3 py-1 text-left">
                                    <div class="absolute inset-y-1 left-0 rounded-r-sm bg-emerald-400/25" style="width: {{ $r['pe_pct'] }}%"></div>
                                    <span class="relative font-medium {{ $r['is_max_pe'] ? 'text-emerald-700 font-bold' : 'text-slate-700' }}">{{ number_format($r['pe_oi']) }}</span>
                                </td>
                                <td class="px-3 py-1 text-left text-slate-500">{{ $r['pe_ltp'] !== null ? number_format((float) $r['pe_ltp'], 2) : '—' }}</td>
                                <td class="px-3 py-1 text-left text-slate-400">{{ $r['pe_volume'] ? number_format($r['pe_volume']) : '·' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="px-4 py-2 text-[11px] text-slate-400">
                Bar length = strike OI relative to the largest on the board.
                <span class="font-medium text-rose-600">Red = call OI</span> (overhead resistance),
                <span class="font-medium text-emerald-600">green = put OI</span> (support below).
                Bold strike = the OI wall on each side.
            </p>
        </div>
    @endif
</div>
