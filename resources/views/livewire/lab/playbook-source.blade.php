<div class="mx-auto max-w-4xl space-y-6">
    <a href="{{ route('lab.create') }}" wire:navigate class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-slate-700">
        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 010 1.06L9.06 10l3.73 3.71a.75.75 0 11-1.06 1.06l-4.25-4.24a.75.75 0 010-1.06l4.25-4.24a.75.75 0 011.06 0z" clip-rule="evenodd"/></svg>
        New strategy
    </a>

    <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-xl font-semibold text-slate-900">Start from a House Playbook</h1>
            <p class="mt-1 text-sm text-slate-500">A proven price-structure pattern, built entirely from market facts. Picking one creates an editable strategy — then edit, backtest, forward-test and deploy the usual way.</p>
        </div>
        <div class="flex items-center gap-2">
            <select wire:model="symbol" class="rounded-md border-slate-300 text-sm">@foreach ($symbols as $s)<option>{{ $s }}</option>@endforeach</select>
            <select wire:model="timeframe" class="rounded-md border-slate-300 text-sm">@foreach ($timeframes as $t)<option>{{ $t }}</option>@endforeach</select>
        </div>
    </header>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        @foreach ($playbooks as $p)
            <div class="flex flex-col rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <h2 class="text-base font-semibold text-slate-900">{{ $p['name'] }}</h2>
                    <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide {{ $p['direction'] === 'bullish' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700' }}">{{ $p['direction'] }}</span>
                </div>
                <p class="mt-2 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Enter when</p>
                <div class="mt-1 flex flex-wrap gap-1">
                    @foreach ($p['conditions'] as $c)
                        <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] text-slate-600">{{ $c }}</span>
                        @unless ($loop->last)<span class="text-[10px] text-slate-300">AND</span>@endunless
                    @endforeach
                </div>
                <p class="mt-3 text-xs text-slate-500">{{ $p['risk'] }}</p>
                <button wire:click="use('{{ $p['slug'] }}')" wire:loading.attr="disabled"
                    class="mt-4 inline-flex items-center justify-center gap-1.5 rounded-md bg-primary-600 px-3 py-2 text-xs font-semibold text-white hover:bg-primary-700 disabled:opacity-60">
                    Use this playbook →
                </button>
            </div>
        @endforeach
    </div>

    <p class="text-xs text-slate-400">Zero candle scanning — every entry condition is a query over stored Price Structure facts. Backfill facts for the instrument first via <code class="rounded bg-slate-100 px-1">structure:build</code>.</p>
</div>
