<div class="space-y-5">
    <div>
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Candles Data</h1>
        <p class="text-sm text-slate-500">Raw historical OHLCV bars in <span class="font-mono text-xs">market_candles</span> — filter and inspect exactly what's stored, per provider.</p>
    </div>

    {{-- Filters --}}
    <div class="grid grid-cols-2 gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-3 lg:grid-cols-6">
        <label class="block">
            <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">Instrument</span>
            <select wire:model.live="instrument" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="">All</option>
                @foreach ($instruments as $i)<option value="{{ $i }}">{{ $i }}</option>@endforeach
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
            <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">Granularity</span>
            <select wire:model.live="granularity" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="">All</option>
                @foreach ($granularities as $g)<option value="{{ $g }}">{{ $g }}</option>@endforeach
            </select>
        </label>
        <label class="block">
            <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">Segment</span>
            <select wire:model.live="segment" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="">All</option>
                @foreach ($segments as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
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

    {{-- Candles table --}}
    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-slate-100 text-[11px] uppercase tracking-wide text-slate-400">
                <tr>
                    <th class="px-3 py-2 font-medium">Time (IST)</th>
                    <th class="px-3 py-2 font-medium">Instrument</th>
                    <th class="px-3 py-2 font-medium">Segment</th>
                    <th class="px-3 py-2 font-medium">Source</th>
                    <th class="px-3 py-2 font-medium">Granularity</th>
                    <th class="px-3 py-2 font-medium">Expiry</th>
                    <th class="px-3 py-2 text-right font-medium">Open</th>
                    <th class="px-3 py-2 text-right font-medium">High</th>
                    <th class="px-3 py-2 text-right font-medium">Low</th>
                    <th class="px-3 py-2 text-right font-medium">Close</th>
                    <th class="px-3 py-2 text-right font-medium">Volume</th>
                    <th class="px-3 py-2 text-right font-medium">OI</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
                @forelse ($candles as $c)
                    <tr class="hover:bg-slate-50">
                        <td class="px-3 py-1.5 font-medium text-slate-700 whitespace-nowrap">{{ $c->ts->timezone('Asia/Kolkata')->format('d M H:i') }}</td>
                        <td class="px-3 py-1.5">{{ $c->instrument }}</td>
                        <td class="px-3 py-1.5 text-slate-500">{{ $c->segment }}</td>
                        <td class="px-3 py-1.5"><span class="rounded bg-slate-100 px-1.5 py-0.5 text-xs font-semibold text-slate-600">{{ $c->source }}</span></td>
                        <td class="px-3 py-1.5 text-slate-500">{{ $c->granularity }}</td>
                        <td class="px-3 py-1.5 text-slate-400">{{ $c->contract_expiry !== '' ? $c->contract_expiry : 'spot' }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ number_format((float) $c->open, 2) }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ number_format((float) $c->high, 2) }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ number_format((float) $c->low, 2) }}</td>
                        <td class="px-3 py-1.5 text-right font-medium tabular-nums">{{ number_format((float) $c->close, 2) }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">{{ $c->volume !== null ? number_format($c->volume) : '—' }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">{{ $c->oi !== null ? number_format($c->oi) : '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="12" class="px-3 py-8 text-center text-sm text-slate-400">No candles match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $candles->links() }}</div>
</div>
