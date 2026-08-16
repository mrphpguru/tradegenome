<div class="space-y-6">
    {{-- Header --}}
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="text-xs uppercase tracking-wide text-slate-500">System · Super admin</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900">Instrument Master</h1>
            <p class="text-sm text-slate-500">{{ number_format($total) }} instruments across all segments. Global reference data — not user-specific.</p>
        </div>
        <button wire:click="syncAllProviders" wire:loading.attr="disabled"
            class="inline-flex items-center gap-2 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 disabled:opacity-60">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 12a8 8 0 0 1 13.66-5.66L20 8M20 4v4h-4M20 12a8 8 0 0 1-13.66 5.66L4 16M4 20v-4h4"/>
            </svg>
            <span wire:loading.remove wire:target="syncAllProviders">Sync all providers</span>
            <span wire:loading wire:target="syncAllProviders">Queuing…</span>
        </button>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
            {{ session('status') }}
        </div>
    @endif

    {{-- PROVIDER PANEL. One row per provider, always all three: a provider with no rows reads as
         "never synced" rather than being absent, because an absent provider is indistinguishable
         from one nobody remembered to add — which is exactly how Fyers went unnoticed. --}}
    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
        <div class="border-b border-slate-100 px-4 py-2 text-xs font-medium uppercase tracking-wide text-slate-500">
            Providers
        </div>
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-400">
                <tr>
                    <th class="px-4 py-2 font-medium">Provider</th>
                    <th class="px-4 py-2 text-right font-medium">Rows</th>
                    <th class="px-4 py-2 text-right font-medium">Segments</th>
                    <th class="px-4 py-2 text-right font-medium">Last sync</th>
                    <th class="px-4 py-2 text-right font-medium">Last automatic</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach ($providers as $p)
                    <tr>
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-2">
                                <span @class([
                                    'h-2 w-2 rounded-full',
                                    'bg-emerald-500'  => $p['state'] === 'ok' || ($p['state'] === 'idle' && $p['rows'] > 0),
                                    'bg-amber-500'    => in_array($p['state'], ['queued', 'running'], true),
                                    'bg-rose-500'     => $p['state'] === 'failed',
                                    'bg-slate-300'    => $p['state'] === 'never',
                                ])></span>
                                <span class="font-semibold text-slate-900">{{ $p['label'] }}</span>
                                @if ($p['state'] === 'never')
                                    <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-medium text-slate-500">never synced</span>
                                @elseif (in_array($p['state'], ['queued', 'running'], true))
                                    <span class="rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-medium text-amber-700">{{ $p['state'] }}</span>
                                @elseif ($p['state'] === 'failed')
                                    <span class="rounded bg-rose-100 px-1.5 py-0.5 text-[11px] font-medium text-rose-700">failed</span>
                                @endif
                            </div>
                            @if ($p['message'])
                                <p class="mt-1 text-xs text-slate-500">{{ $p['message'] }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums text-slate-700">
                            {{ number_format($p['rows']) }}
                            <span class="text-xs text-slate-400">instruments</span>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums text-slate-500">
                            {{ $p['exchanges'] }} <span class="text-xs text-slate-400">segments</span>
                        </td>
                        <td class="px-4 py-3 text-right text-xs text-slate-500">
                            <div>{{ $p['last_synced_at']?->diffForHumans() ?? '—' }}</div>
                            @if ($p['trigger'])
                                <div class="text-[11px] text-slate-400">
                                    {{ $p['trigger'] === 'auto' ? 'scheduled' : 'manual' }}
                                </div>
                            @endif
                        </td>
                        {{-- Reported apart from the last sync of any kind: a manual click must not
                             be mistaken for evidence that the schedule is alive. --}}
                        <td class="px-4 py-3 text-right text-xs">
                            @if ($p['last_auto_at'])
                                <div class="{{ $p['last_auto_ok'] === false ? 'text-rose-600' : 'text-slate-500' }}">
                                    {{ $p['last_auto_at']->diffForHumans() }}
                                </div>
                                <div class="text-[11px] text-slate-400">
                                    {{ $p['last_auto_at']->timezone('Asia/Kolkata')->format('d M, H:i') }} IST
                                    @if ($p['last_auto_ok'] === false) · failed @endif
                                </div>
                            @else
                                <div class="text-amber-600">not yet run</div>
                                <div class="text-[11px] text-slate-400">scheduled daily</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right">
                            <button wire:click="syncProvider('{{ $p['key'] }}')"
                                    wire:loading.attr="disabled" wire:target="syncProvider('{{ $p['key'] }}')"
                                    class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 transition hover:border-slate-400 hover:text-slate-900 disabled:opacity-50">
                                <span wire:loading.remove wire:target="syncProvider('{{ $p['key'] }}')">Sync {{ $p['label'] }}</span>
                                <span wire:loading wire:target="syncProvider('{{ $p['key'] }}')">Queuing…</span>
                            </button>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="border-t border-slate-100 px-4 py-2 text-xs text-slate-400">
            Syncs run on the queue and report their own result here. A new provider appears as soon as
            it is registered — no code change is needed to see it.
        </p>
    </div>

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
