<div class="space-y-5">
    <div>
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Candles Data</h1>
        <p class="mt-1 text-sm text-slate-500">Raw historical OHLCV bars in <span class="font-mono text-xs">market_candles</span> — filter, sort, and inspect exactly what's stored, per provider.</p>
    </div>

    {{-- Filters (disabled while a request is loading so it's clear the change registered) --}}
    <div class="grid grid-cols-2 gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:grid-cols-3 lg:grid-cols-6"
         wire:loading.class="opacity-60">
        @php
            $selectClass = 'mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 disabled:cursor-wait';
            $labelClass = 'text-[11px] font-medium uppercase tracking-wide text-slate-400';
        @endphp
        <label class="block">
            <span class="{{ $labelClass }}">Instrument</span>
            <select wire:model.live="instrument" wire:loading.attr="disabled" class="{{ $selectClass }}">
                <option value="">All</option>
                @foreach ($instruments as $i)<option value="{{ $i }}">{{ $i }}</option>@endforeach
            </select>
        </label>
        <label class="block">
            <span class="{{ $labelClass }}">Source</span>
            <select wire:model.live="source" wire:loading.attr="disabled" class="{{ $selectClass }}">
                <option value="">All</option>
                @foreach ($sources as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
            </select>
        </label>
        <label class="block">
            <span class="{{ $labelClass }}">Granularity</span>
            <select wire:model.live="granularity" wire:loading.attr="disabled" class="{{ $selectClass }}">
                <option value="">All</option>
                @foreach ($granularities as $g)<option value="{{ $g }}">{{ $g }}</option>@endforeach
            </select>
        </label>
        <label class="block">
            <span class="{{ $labelClass }}">Segment</span>
            <select wire:model.live="segment" wire:loading.attr="disabled" class="{{ $selectClass }}">
                <option value="">All</option>
                @foreach ($segments as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
            </select>
        </label>
        <label class="block">
            <span class="{{ $labelClass }}">From (IST)</span>
            <input type="date" wire:model.live="from" wire:loading.attr="disabled" class="{{ $selectClass }}">
        </label>
        <label class="block">
            <span class="{{ $labelClass }}">To (IST)</span>
            <input type="date" wire:model.live="to" wire:loading.attr="disabled" class="{{ $selectClass }}">
        </label>
    </div>

    {{-- Candles table --}}
    @php
        $cols = [
            ['key' => 'ts', 'label' => 'Time (IST)', 'align' => 'left'],
            ['key' => 'instrument', 'label' => 'Instrument', 'align' => 'left'],
            ['key' => 'segment', 'label' => 'Segment', 'align' => 'left'],
            ['key' => 'source', 'label' => 'Source', 'align' => 'left'],
            ['key' => 'granularity', 'label' => 'Granularity', 'align' => 'left'],
            ['key' => 'contract_expiry', 'label' => 'Expiry', 'align' => 'left'],
            ['key' => 'open', 'label' => 'Open', 'align' => 'right'],
            ['key' => 'high', 'label' => 'High', 'align' => 'right'],
            ['key' => 'low', 'label' => 'Low', 'align' => 'right'],
            ['key' => 'close', 'label' => 'Close', 'align' => 'right'],
            ['key' => 'volume', 'label' => 'Volume', 'align' => 'right'],
            ['key' => 'oi', 'label' => 'OI', 'align' => 'right'],
        ];
    @endphp
    <div class="relative overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        {{-- Slim top progress bar — shows a request is in flight WITHOUT covering the results
             (a heavy OHLCV-column sort scans the table and can take a few seconds). --}}
        <div wire:loading.delay class="absolute inset-x-0 top-0 z-10 h-0.5 overflow-hidden bg-primary-100">
            <div class="h-full w-2/5 animate-pulse rounded-full bg-primary-600"></div>
        </div>

        {{-- Results stay visible, just dimmed, while the next page loads. --}}
        <div class="overflow-x-auto transition-opacity duration-200" wire:loading.class.delay="opacity-40 pointer-events-none">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50/80 text-[11px] uppercase tracking-wider text-slate-500">
                    <tr>
                        @foreach ($cols as $col)
                            @php $isActive = $sort === $col['key']; @endphp
                            <th class="px-3 py-2 {{ $col['align'] === 'right' ? 'text-right' : '' }}">
                                <button type="button" wire:click="sortBy('{{ $col['key'] }}')"
                                    @class([
                                        'group inline-flex items-center gap-1 font-semibold uppercase tracking-wider transition hover:text-slate-800',
                                        'flex-row-reverse' => $col['align'] === 'right',
                                        'text-primary-700' => $isActive,
                                        'text-slate-500' => ! $isActive,
                                    ])>
                                    <span>{{ $col['label'] }}</span>
                                    @if ($isActive)
                                        <svg class="h-3 w-3 {{ $dir === 'asc' ? '' : 'rotate-180' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="m6 15 6-6 6 6"/></svg>
                                    @else
                                        <svg class="h-3 w-3 text-slate-300 opacity-0 transition group-hover:opacity-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m8 9 4-4 4 4M8 15l4 4 4-4"/></svg>
                                    @endif
                                </button>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($candles as $c)
                        <tr class="hover:bg-slate-50">
                            <td class="px-3 py-1.5 font-medium text-slate-700 whitespace-nowrap">{{ $c->ts->timezone('Asia/Kolkata')->format('d M H:i') }}</td>
                            <td class="px-3 py-1.5 font-semibold text-slate-900">{{ $c->instrument }}</td>
                            <td class="px-3 py-1.5 text-slate-500">{{ $c->segment }}</td>
                            <td class="px-3 py-1.5"><span class="rounded bg-slate-100 px-1.5 py-0.5 text-xs font-semibold text-slate-600">{{ $c->source }}</span></td>
                            <td class="px-3 py-1.5 text-slate-500">{{ $c->granularity }}</td>
                            <td class="px-3 py-1.5 text-slate-400 whitespace-nowrap">
                                @if ($c->contract_expiry === 'front')
                                    <span title="Continuous front-month series">front</span>@if (! empty($frontExpiries[$c->id]))<span class="text-slate-300"> · {{ $frontExpiries[$c->id] }}</span>@endif
                                @elseif ($c->contract_expiry !== '')
                                    {{ $c->contract_expiry }}
                                @else
                                    spot
                                @endif
                            </td>
                            <td class="px-3 py-1.5 text-right tabular-nums">{{ number_format((float) $c->open, 2) }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums">{{ number_format((float) $c->high, 2) }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums">{{ number_format((float) $c->low, 2) }}</td>
                            <td class="px-3 py-1.5 text-right font-medium tabular-nums">{{ number_format((float) $c->close, 2) }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">{{ $c->volume !== null ? number_format($c->volume) : '—' }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">{{ $c->oi !== null ? number_format($c->oi) : '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="12" class="px-3 py-10 text-center text-sm text-slate-400">No candles match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="border-t border-slate-100 px-4 py-3">{{ $candles->links() }}</div>
    </div>
</div>
