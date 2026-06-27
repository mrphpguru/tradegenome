<div class="space-y-6">

    {{-- ============================================
         Header
         ============================================ --}}
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-lg font-semibold text-slate-900">Strategy Lab</h1>
            <p class="mt-0.5 text-sm text-slate-500">Deployment command center · validate, deploy, and track strategies forward</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('lab.build') }}" wire:navigate
                class="inline-flex items-center gap-1.5 rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:border-slate-300">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M5 3a2 2 0 00-2 2v2h14V5a2 2 0 00-2-2H5zM3 9v6a2 2 0 002 2h10a2 2 0 002-2V9H3zm4 2h6a1 1 0 110 2H7a1 1 0 110-2z"/></svg>
                Build a Sequence
            </a>
            <a href="{{ route('lab.wizard') }}" wire:navigate
                class="inline-flex items-center gap-1.5 rounded-md bg-primary-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-700">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                New Strategy
            </a>
        </div>
    </header>

    {{-- ============================================
         Summary cards
         ============================================ --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @php
            $cards = [
                ['label' => 'Total Strategies',     'value' => $stats['total'],         'accent' => 'slate',   'dot' => 'bg-slate-400'],
                ['label' => 'Runnable',             'value' => $stats['runnable'],      'accent' => 'emerald', 'dot' => 'bg-emerald-500'],
                ['label' => 'Active Forward Tests', 'value' => $stats['activeForward'], 'accent' => 'primary', 'dot' => 'bg-primary-500'],
                ['label' => 'Blocked',              'value' => $stats['blocked'],       'accent' => 'amber',   'dot' => 'bg-amber-500'],
            ];
        @endphp
        @foreach ($cards as $c)
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="flex items-center gap-2 text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                    <span class="h-1.5 w-1.5 rounded-full {{ $c['dot'] }}"></span>{{ $c['label'] }}
                </div>
                <div class="mt-2 font-mono text-3xl font-semibold tabular-nums text-slate-900">{{ $c['value'] }}</div>
            </div>
        @endforeach
    </div>

    {{-- ============================================
         Ready to Deploy — the operational focus
         ============================================ --}}
    <section>
        <div class="mb-3 flex items-end justify-between">
            <div>
                <h2 class="text-sm font-semibold text-slate-900">Ready to Deploy</h2>
                <p class="text-xs text-slate-500">Runnable strategies — deploy to start capturing forward-test evidence</p>
            </div>
            <span class="text-xs text-slate-400">{{ $ready->count() }} ready</span>
        </div>

        @if ($ready->isEmpty())
            <div class="rounded-2xl border border-dashed border-slate-200 bg-white px-5 py-10 text-center">
                <p class="text-sm font-medium text-slate-600">Nothing ready to deploy</p>
                <p class="mt-1 text-xs text-slate-400">A strategy is deployable once its rules are expressible and its candles are present.</p>
            </div>
        @else
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($ready as $row)
                    <div class="flex flex-col rounded-2xl border border-slate-200 bg-white p-4 shadow-sm ring-1 ring-transparent transition hover:border-primary-200 hover:ring-primary-100">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <a href="{{ route('lab.strategy', $row['id']) }}" wire:navigate
                                    class="font-semibold text-slate-900 hover:text-primary-700">{{ $row['name'] }}</a>
                                <span class="mt-0.5 inline-block font-mono text-xs text-slate-500">{{ $row['instrument'] }} · {{ $row['granularity'] }}</span>
                            </div>
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Runnable
                            </span>
                        </div>

                        <p class="mt-3 font-mono text-[11px] text-slate-400">
                            {{ number_format($row['coverage']['points']) }} bars · {{ $row['coverage']['start'] }} → {{ $row['coverage']['end'] }}
                            · {{ number_format($row['coverage']['completeness'], 0) }}%
                        </p>

                        <div class="mt-4 flex items-center gap-2">
                            <button type="button" disabled
                                title="Forward deploy ships in step 4 (FT-1)"
                                class="inline-flex flex-1 cursor-not-allowed items-center justify-center gap-1.5 rounded-lg bg-primary-600/90 px-3 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3.105 2.289a.75.75 0 00-.826.95l1.414 4.926A1.5 1.5 0 005.135 9.25h6.115a.75.75 0 010 1.5H5.135a1.5 1.5 0 00-1.442 1.085l-1.414 4.926a.75.75 0 00.826.95 28.897 28.897 0 0015.293-7.155.75.75 0 000-1.114A28.897 28.897 0 003.105 2.289z"/></svg>
                                Deploy
                            </button>
                            <button type="button" disabled
                                title="Backtest page ships in step 3"
                                class="inline-flex cursor-not-allowed items-center justify-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-400">
                                Backtest
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    {{-- ============================================
         Active Forward Tests — what's running now
         ============================================ --}}
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
            <h2 class="text-sm font-semibold text-slate-900">Active Forward Tests</h2>
            <span class="text-xs text-slate-400">{{ count($forwardTests) }} running</span>
        </div>
        @if (count($forwardTests) === 0)
            <div class="px-5 py-10 text-center">
                <div class="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-slate-100 text-slate-400">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="h-5 w-5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 12a8 8 0 0 1 8-8M7.5 12a4.5 4.5 0 0 1 4.5-4.5M12 12h.01M12 16v4"/>
                    </svg>
                </div>
                <p class="mt-3 text-sm font-medium text-slate-600">No forward tests deployed yet</p>
                <p class="mt-1 text-xs text-slate-400">Open a runnable strategy and deploy it from its Forward Test tab.</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-100 text-sm">
                    <thead>
                        <tr class="text-left text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                            <th class="px-5 py-2.5">Strategy</th>
                            <th class="px-3 py-2.5">Instrument</th>
                            <th class="px-3 py-2.5">Status</th>
                            <th class="px-3 py-2.5">Deployed</th>
                            <th class="px-3 py-2.5 text-right">Fwd trades</th>
                            <th class="px-3 py-2.5 text-right">Net return</th>
                            <th class="px-3 py-2.5 text-right">Max DD</th>
                            <th class="px-3 py-2.5 text-right">vs Backtest</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-50">
                        @foreach ($forwardTests as $ft)
                            @php
                                $net = $ft['netReturn'];
                                $dd = $ft['maxDd'];
                                $delta = $ft['delta'];
                            @endphp
                            <tr class="transition hover:bg-slate-50/70">
                                {{-- health accent: green winning · red losing --}}
                                <td @class([
                                    'border-l-4 px-5 py-3',
                                    'border-emerald-400' => $net !== null && $net >= 0,
                                    'border-rose-400' => $net !== null && $net < 0,
                                    'border-slate-200' => $net === null,
                                ])>
                                    <a href="{{ route('lab.strategy', $ft['strategyId']) }}?tab=forward" wire:navigate
                                        class="font-medium text-slate-900 hover:text-primary-700">{{ $ft['name'] }}</a>
                                </td>
                                <td class="px-3 py-3 font-mono text-xs text-slate-500">{{ $ft['instrument'] }} · {{ $ft['granularity'] }}</td>
                                <td class="px-3 py-3">
                                    <span @class([
                                        'inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[11px] font-medium',
                                        'bg-emerald-50 text-emerald-700' => $ft['status'] === 'Active',
                                        'bg-slate-100 text-slate-600' => $ft['status'] !== 'Active',
                                    ])>
                                        <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $ft['status'] === 'Active', 'bg-slate-400' => $ft['status'] !== 'Active'])></span>
                                        {{ $ft['status'] }}
                                    </span>
                                    @if ($ft['breached'])
                                        <span class="ml-1 inline-flex items-center rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-bold text-rose-700" title="Breached your kill-switches">⚠ KILL</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3 font-mono text-xs text-slate-500">{{ $ft['deployedAt'] }}</td>
                                <td class="px-3 py-3 text-right font-mono text-xs tabular-nums text-slate-600">{{ number_format($ft['trades']) }}</td>
                                <td @class(['px-3 py-3 text-right font-mono text-xs font-semibold tabular-nums', 'text-emerald-700' => $net !== null && $net >= 0, 'text-rose-700' => $net !== null && $net < 0, 'text-slate-400' => $net === null])>
                                    {{ $net === null ? '—' : ($net >= 0 ? '+' : '').number_format($net, 2).'%' }}
                                </td>
                                {{-- drawdown by severity --}}
                                <td @class([
                                    'px-3 py-3 text-right font-mono text-xs tabular-nums',
                                    'text-slate-500' => $dd === null || $dd <= 5,
                                    'text-amber-600' => $dd !== null && $dd > 5 && $dd <= 15,
                                    'text-rose-700' => $dd !== null && $dd > 15,
                                ])>{{ $dd === null ? '—' : number_format($dd, 2).'%' }}</td>
                                {{-- vs backtest: deteriorating ↓ / holding ↑ --}}
                                <td @class(['px-3 py-3 text-right font-mono text-xs tabular-nums', 'text-emerald-700' => $delta !== null && $delta >= 0, 'text-rose-700' => $delta !== null && $delta < 0, 'text-slate-400' => $delta === null])>
                                    @if ($delta !== null){{ $delta >= 0 ? '▲' : '▼' }} {{ ($delta >= 0 ? '+' : '').number_format($delta, 2) }} pp @else — @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- ============================================
         Registry — full list, lighter weight
         ============================================ --}}
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
            <div>
                <h2 class="text-sm font-semibold text-slate-900">Registry</h2>
                <p class="text-xs text-slate-400">All strategies, including blocked</p>
            </div>
            <button type="button" disabled
                title="Compare page ships in step 5"
                class="inline-flex cursor-not-allowed items-center gap-1.5 rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-400">
                Compare{{ $selectedCount ? " ($selectedCount)" : '' }}
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-100 text-sm">
                <thead>
                    <tr class="text-left text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                        <th class="w-10 px-5 py-2.5"></th>
                        <th class="px-3 py-2.5">Name</th>
                        <th class="px-3 py-2.5">Scope</th>
                        <th class="px-3 py-2.5">State</th>
                        <th class="px-3 py-2.5 text-right"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-50">
                    @forelse ($rows as $row)
                        @php($expr = $row['expressibility'])
                        @php($cov = $row['coverage'])
                        <tr class="transition hover:bg-slate-50/70">
                            <td class="px-5 py-3 align-middle">
                                <input type="checkbox" wire:click="toggle({{ $row['id'] }})"
                                    @checked($selected[$row['id']] ?? false)
                                    class="h-4 w-4 rounded border-slate-300 text-primary-600 focus:ring-primary-500/40">
                            </td>

                            <td class="px-3 py-3 align-middle">
                                <a href="{{ route('lab.strategy', $row['id']) }}" wire:navigate
                                    class="font-medium text-slate-900 hover:text-primary-700">{{ $row['name'] }}</a>
                                {{-- metadata de-emphasized --}}
                                <span class="ml-2 text-[11px] text-slate-400">{{ $row['style'] }} · {{ ucfirst($row['status']) }}</span>
                            </td>

                            <td class="px-3 py-3 align-middle">
                                <span class="font-mono text-xs text-slate-500">{{ $row['instrument'] ?: '—' }} · {{ $row['granularity'] }}</span>
                            </td>

                            <td class="px-3 py-3 align-middle">
                                @if (! $expr->ok)
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-rose-50 px-2 py-0.5 text-[11px] font-medium text-rose-700"
                                        title="{{ $expr->reason }}">
                                        <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>DSL gap
                                    </span>
                                @elseif ($cov === null)
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700"
                                        title="No candles ingested for this scope">
                                        <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>No data
                                    </span>
                                @else
                                    <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-700"
                                        title="{{ number_format($cov['points']) }} bars · {{ $cov['start'] }} → {{ $cov['end'] }}">
                                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Runnable
                                    </span>
                                @endif
                            </td>

                            <td class="px-3 py-3 align-middle text-right">
                                <a href="{{ route('lab.strategy', $row['id']) }}" wire:navigate
                                    class="text-xs font-medium text-primary-600 hover:text-primary-700">View →</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-5 py-10 text-center text-sm text-slate-500">
                                No strategies yet. Seed the study examples with
                                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-700">php artisan lab:seed-strategies</code>.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
