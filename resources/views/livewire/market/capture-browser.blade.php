<div class="space-y-5">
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
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ $c->strikes_count }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">{{ $c->future_ref !== null ? number_format((float) $c->future_ref, 2) : '—' }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">{{ $c->atm_strike !== null ? number_format((float) $c->atm_strike, 2) : '—' }}</td>
                        <td class="px-3 py-1.5 text-right">
                            <button type="button" wire:click="inspect({{ $c->id }})" class="text-xs font-semibold text-primary-700 hover:text-primary-800">Strikes →</button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="px-3 py-8 text-center text-sm text-slate-400">No captures match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $captures->links() }}</div>

    {{-- Strike-grid detail --}}
    @if ($selected !== null)
        <div class="rounded-xl border border-primary-200 bg-white">
            <div class="flex items-center justify-between border-b border-slate-100 px-4 py-3">
                <h2 class="text-sm font-semibold text-slate-900">
                    {{ $selected->underlying }} · {{ $selected->captured_at->timezone('Asia/Kolkata')->format('d M H:i') }} IST ·
                    <span class="font-normal text-slate-500">{{ $selected->source }} · {{ $selected->strikes->count() }} strikes</span>
                </h2>
                <button type="button" wire:click="closeDetail" class="text-xs font-semibold text-slate-500 hover:text-slate-700">Close ✕</button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-right text-xs tabular-nums">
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
                        @foreach ($selected->strikes as $s)
                            <tr @class(['hover:bg-slate-50', 'bg-amber-50/60' => $selected->atm_strike !== null && (float) $s->strike === (float) $selected->atm_strike])>
                                <td class="px-3 py-1 text-slate-400">{{ $s->ce_volume }}</td>
                                <td class="px-3 py-1 text-slate-500">{{ $s->ce_ltp !== null ? number_format((float) $s->ce_ltp, 2) : '—' }}</td>
                                <td class="px-3 py-1 font-medium text-slate-700">{{ number_format($s->ce_oi) }}</td>
                                <td class="px-3 py-1 text-center font-semibold text-slate-900">{{ number_format((float) $s->strike, 2) }}</td>
                                <td class="px-3 py-1 text-left font-medium text-slate-700">{{ number_format($s->pe_oi) }}</td>
                                <td class="px-3 py-1 text-left text-slate-500">{{ $s->pe_ltp !== null ? number_format((float) $s->pe_ltp, 2) : '—' }}</td>
                                <td class="px-3 py-1 text-left text-slate-400">{{ $s->pe_volume }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
