<div class="space-y-5"
     x-data
     x-on:strikes-inspected.window="requestAnimationFrame(() => document.getElementById('strike-detail')?.scrollIntoView({ behavior: 'smooth', block: 'start' }))">
    <div>
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Captures Data</h1>
        <p class="text-sm text-slate-500">Raw option-chain snapshots in the warehouse — filter and drill into the strike grid. <span class="font-medium text-slate-700">source</span> shows which provider filled each capture.</p>
    </div>

    {{-- Filters --}}
    <div class="grid grid-cols-2 gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-3 lg:grid-cols-6">
        <label class="block">
            <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">Underlying</span>
            <select wire:model.live="underlying" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="">All</option>
                @foreach ($underlyings as $u)<option value="{{ $u }}">{{ $u }}</option>@endforeach
            </select>
        </label>
        <label class="block">
            <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">Source</span>
            <select wire:model.live="source" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="">All</option>
                @foreach ($sources as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
            </select>
        </label>
        <label class="block">
            <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">Status</span>
            <select wire:model.live="status" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="">All</option>
                @foreach ($statuses as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
            </select>
        </label>
        <label class="block">
            <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">Exchange</span>
            <select wire:model.live="exchange" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="">All</option>
                @foreach ($exchanges as $e)<option value="{{ $e }}">{{ $e }}</option>@endforeach
            </select>
        </label>
        <label class="block">
            <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">From (IST)</span>
            <input type="date" wire:model.live="from" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
        </label>
        <label class="block">
            <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">To (IST)</span>
            <input type="date" wire:model.live="to" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
        </label>
    </div>

    {{-- Captures table --}}
    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-slate-100 text-[11px] uppercase tracking-wide text-slate-400">
                <tr>
                    <th class="px-3 py-2 font-medium">Captured (IST)</th>
                    <th class="px-3 py-2 font-medium">Underlying</th>
                    <th class="px-3 py-2 font-medium">Exchange</th>
                    <th class="px-3 py-2 font-medium">Expiry</th>
                    <th class="px-3 py-2 font-medium">Source</th>
                    <th class="px-3 py-2 font-medium">Status</th>
                    <th class="px-3 py-2 text-right font-medium">Legs</th>
                    <th class="px-3 py-2 text-right font-medium">Strikes</th>
                    <th class="px-3 py-2 text-right font-medium">Future</th>
                    <th class="px-3 py-2 text-right font-medium">ATM</th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
                @forelse ($captures as $c)
                    <tr @class(['hover:bg-slate-50', 'bg-primary-50' => $selected?->id === $c->id])>
                        <td class="px-3 py-1.5 font-medium text-slate-700 whitespace-nowrap">{{ $c->captured_at->timezone('Asia/Kolkata')->format('d M H:i') }}</td>
                        <td class="px-3 py-1.5">{{ $c->underlying }}</td>
                        <td class="px-3 py-1.5 text-slate-500">{{ $c->exchange }}</td>
                        <td class="px-3 py-1.5 text-slate-500">{{ $c->expiry_date->format('d M') }}</td>
                        <td class="px-3 py-1.5"><span class="rounded bg-slate-100 px-1.5 py-0.5 text-xs font-semibold text-slate-600">{{ $c->source }}</span></td>
                        <td class="px-3 py-1.5">
                            <span @class([
                                'rounded px-1.5 py-0.5 text-xs font-semibold',
                                'bg-emerald-50 text-emerald-700' => $c->status === 'ok',
                                'bg-amber-50 text-amber-700' => $c->status === 'partial',
                                'bg-rose-50 text-rose-700' => $c->status === 'failed',
                            ])>{{ $c->status }}</span>
                        </td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ $c->leg_count }}</td>
                        <td class="px-3 py-1.5 text-right">
                            <button type="button" wire:click="inspect({{ $c->id }})"
                                class="cursor-pointer tabular-nums font-semibold text-primary-700 underline decoration-dotted underline-offset-2 hover:text-primary-800">{{ $c->strikes_count }}</button>
                        </td>
                        <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">{{ $c->future_ref !== null ? number_format((float) $c->future_ref, 2) : '—' }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">{{ $c->atm_strike !== null ? number_format((float) $c->atm_strike, 2) : '—' }}</td>
                        <td class="px-3 py-1.5 text-right">
                            <button type="button" wire:click="inspect({{ $c->id }})"
                                class="cursor-pointer text-xs font-semibold text-primary-700 underline decoration-dotted underline-offset-2 hover:text-primary-800">View chain</button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="px-3 py-8 text-center text-sm text-slate-400">No captures match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $captures->links() }}</div>

    {{-- Strike-grid detail: option-chain OI profile --}}
    @if ($selected !== null && $detail !== null)
        <div id="strike-detail" wire:key="detail-{{ $selected->id }}"
             class="scroll-mt-20 rounded-xl border border-primary-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-4 py-3">
                <h2 class="text-sm font-semibold text-slate-900">
                    {{ $selected->underlying }} · {{ $selected->captured_at->timezone('Asia/Kolkata')->format('d M H:i') }} IST
                    <span class="font-normal text-slate-500">· {{ $selected->source }} · expiry {{ $selected->expiry_date->format('d M') }} · {{ count($detail['rows']) }} strikes</span>
                </h2>
                <button type="button" wire:click="closeDetail" class="text-xs font-semibold text-slate-500 hover:text-slate-700">Close ✕</button>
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
                    <div>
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
