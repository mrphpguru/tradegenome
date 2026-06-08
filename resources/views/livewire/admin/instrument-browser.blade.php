<div class="space-y-6">
    {{-- Header --}}
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="text-xs uppercase tracking-wide text-slate-500">System · Super admin</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900">Instrument Master</h1>
            <p class="text-sm text-slate-500">{{ number_format($total) }} instruments across all segments. Global reference data — not user-specific.</p>
        </div>
        <button wire:click="syncNow" wire:loading.attr="disabled"
            class="inline-flex items-center gap-2 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 disabled:opacity-60">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 12a8 8 0 0 1 13.66-5.66L20 8M20 4v4h-4M20 12a8 8 0 0 1-13.66 5.66L4 16M4 20v-4h4"/>
            </svg>
            <span wire:loading.remove wire:target="syncNow">Re-sync from broker</span>
            <span wire:loading wire:target="syncNow">Queuing…</span>
        </button>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
            {{ session('status') }}
        </div>
    @endif

    {{-- Segment counts --}}
    <div class="flex flex-wrap gap-2">
        @foreach ($counts as $seg => $c)
            <button wire:click="$set('exchange', '{{ $exchange === $seg ? '' : $seg }}')"
                @class([
                    'rounded-full border px-3 py-1 text-xs font-medium transition',
                    'border-primary-300 bg-primary-50 text-primary-700' => $exchange === $seg,
                    'border-slate-200 bg-white text-slate-600 hover:bg-slate-50' => $exchange !== $seg,
                ])>
                {{ $seg }} · {{ number_format($c) }}
            </button>
        @endforeach
    </div>

    {{-- Filters --}}
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-5">
        <input type="search" wire:model.live.debounce.400ms="search" placeholder="Search symbol or name…"
            class="rounded-lg border-slate-200 bg-white text-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 sm:col-span-2">
        <select wire:model.live="source" class="rounded-lg border-slate-200 bg-white text-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
            <option value="">All sources</option>
            @foreach ($sources as $s)
                <option value="{{ $s }}">{{ $s }}</option>
            @endforeach
        </select>
        <select wire:model.live="type" class="rounded-lg border-slate-200 bg-white text-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
            <option value="">All types</option>
            @foreach ($types as $t)
                <option value="{{ $t }}">{{ $t }}</option>
            @endforeach
        </select>
        <select wire:model.live="active" class="rounded-lg border-slate-200 bg-white text-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
            <option value="">Active &amp; inactive</option>
            <option value="1">Active only</option>
            <option value="0">Inactive only</option>
        </select>
    </div>

    {{-- Table --}}
    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-100 text-sm">
            <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="px-4 py-2.5 font-medium">Symbol</th>
                    <th class="px-4 py-2.5 font-medium">Name</th>
                    <th class="px-4 py-2.5 font-medium">Src</th>
                    <th class="px-4 py-2.5 font-medium">Exch</th>
                    <th class="px-4 py-2.5 font-medium">Type</th>
                    <th class="px-4 py-2.5 font-medium">Expiry</th>
                    <th class="px-4 py-2.5 text-right font-medium">Strike</th>
                    <th class="px-4 py-2.5 text-center font-medium">Opt</th>
                    <th class="px-4 py-2.5 text-right font-medium">Lot</th>
                    <th class="px-4 py-2.5 text-right font-medium">Token</th>
                    <th class="px-4 py-2.5 text-center font-medium">Active</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
                @forelse ($instruments as $instrument)
                    <tr class="hover:bg-slate-50/60">
                        <td class="px-4 py-2.5 font-medium text-slate-900">{{ $instrument->symbol }}</td>
                        <td class="px-4 py-2.5 text-slate-600">{{ $instrument->name }}</td>
                        <td class="px-4 py-2.5 text-slate-500">{{ $instrument->source }}</td>
                        <td class="px-4 py-2.5 text-slate-600">{{ $instrument->exchange }}</td>
                        <td class="px-4 py-2.5 text-slate-600">{{ $instrument->instrument_type }}</td>
                        <td class="px-4 py-2.5 text-slate-600">{{ $instrument->expiry_date?->format('d M Y') }}</td>
                        <td class="px-4 py-2.5 text-right text-slate-600">{{ $instrument->strike_price ? rtrim(rtrim($instrument->strike_price, '0'), '.') : '' }}</td>
                        <td class="px-4 py-2.5 text-center text-slate-600">{{ $instrument->option_type }}</td>
                        <td class="px-4 py-2.5 text-right text-slate-600">{{ $instrument->lot_size }}</td>
                        <td class="px-4 py-2.5 text-right font-mono text-xs text-slate-400">{{ $instrument->instrument_token }}</td>
                        <td class="px-4 py-2.5 text-center">
                            <button wire:click="toggleActive({{ $instrument->id }})"
                                @class([
                                    'rounded-full px-2 py-0.5 text-xs font-medium',
                                    'bg-emerald-50 text-emerald-700' => $instrument->is_active,
                                    'bg-slate-100 text-slate-500' => ! $instrument->is_active,
                                ])>
                                {{ $instrument->is_active ? 'Active' : 'Inactive' }}
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="px-4 py-10 text-center text-slate-500">No instruments match these filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $instruments->links() }}</div>
</div>
