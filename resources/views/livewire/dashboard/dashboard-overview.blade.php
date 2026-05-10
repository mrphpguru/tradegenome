@php
    use App\Domain\Execution\Support\PnlCalculator;

    $fmtPnl = static fn (string $v): string => rtrim(rtrim($v, '0'), '.') ?: '0';

    $user      = auth()->user();
    $firstName = trim(explode(' ', $user->name ?? 'Trader')[0]) ?: 'Trader';
    $hour      = (int) now()->format('G');
    $greeting  = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

    // Win/loss split for the inline bar
    $resolved   = $resolvedClosed;
    $winnersPct = $resolved > 0 ? round(($stats['winners'] / $resolved) * 100, 1) : 0;
    $losersPct  = $resolved > 0 ? round(($stats['losers']  / $resolved) * 100, 1) : 0;

    // Activity mix proportions for the donut
    $activityTotal = max(1, $stats['planned'] + $stats['open'] + $stats['closed'] + $stats['cancelled'] + $stats['abandoned']);
    $segments = [
        ['label' => 'Planned',   'value' => $stats['planned'],   'color' => '#f59e0b'],
        ['label' => 'Open',      'value' => $stats['open'],      'color' => '#5b5fff'],
        ['label' => 'Closed',    'value' => $stats['closed'],    'color' => '#10b981'],
        ['label' => 'Cancelled', 'value' => $stats['cancelled'], 'color' => '#94a3b8'],
        ['label' => 'Abandoned', 'value' => $stats['abandoned'], 'color' => '#cbd5e1'],
    ];
@endphp

<div class="space-y-6">
    {{-- ───────── Hero ───────── --}}
    <section class="relative overflow-hidden rounded-3xl border border-slate-200 bg-white p-6 sm:p-8">
        <div class="absolute -right-24 -top-24 h-72 w-72 rounded-full bg-gradient-to-br from-primary-100 to-transparent blur-3xl"></div>
        <div class="relative flex flex-col gap-6 lg:flex-row lg:items-center lg:justify-between">
            <div class="space-y-2">
                <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">{{ now()->format('l, F j') }}</p>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">
                    {{ $greeting }}, {{ $firstName }}.
                </h1>
                <p class="max-w-xl text-sm text-slate-500">
                    @if ($stats['open'] > 0)
                        You have <span class="font-semibold text-slate-900">{{ $stats['open'] }}</span> open {{ Str::plural('position', $stats['open']) }}@if ($winRate !== null), and a <span class="font-semibold text-slate-900">{{ $winRate }}%</span> win rate across {{ $resolvedClosed }} resolved {{ Str::plural('execution', $resolvedClosed) }}@endif. Stay disciplined — review your plan before adjusting.
                    @elseif ($stats['total'] > 0)
                        No positions are open right now. Use the quiet to review past trades and refine your strategies.
                    @else
                        Welcome to TradeGenome. Plan your first execution to begin building your performance signal.
                    @endif
                </p>
                <div class="flex flex-wrap items-center gap-2 pt-2">
                    <a href="{{ route('executions.create') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                        New Execution
                    </a>
                    <a href="{{ route('strategies.index') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:border-slate-300 hover:bg-slate-50">
                        Browse strategies
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                    </a>
                </div>
            </div>

            {{-- Tiny KPI summary --}}
            <dl class="grid grid-cols-3 gap-4 rounded-2xl border border-slate-200 bg-slate-50/60 p-4 lg:min-w-[26rem]">
                <div>
                    <dt class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Total</dt>
                    <dd class="mt-1 text-xl font-semibold text-slate-900">{{ number_format($stats['total']) }}</dd>
                </div>
                <div>
                    <dt class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Open</dt>
                    <dd class="mt-1 text-xl font-semibold text-primary-700">{{ number_format($stats['open']) }}</dd>
                </div>
                <div>
                    <dt class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Win Rate</dt>
                    <dd class="mt-1 text-xl font-semibold text-slate-900">{{ $winRate !== null ? $winRate.'%' : '—' }}</dd>
                </div>
            </dl>
        </div>
    </section>

    {{-- ───────── KPI strip ───────── --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-stat-card
            label="Open Positions"
            :value="number_format($stats['open'])"
            :meta="$stats['open'] > 0 ? 'Active right now' : 'Nothing open'"
            tone="accent"
        >
            <x-slot:icon>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" class="h-5 w-5">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3 12h4l3-9 4 18 3-9h4"/>
                </svg>
            </x-slot:icon>
        </x-stat-card>

        <x-stat-card
            label="Realized P&L"
            :tone="$pnlTone"
            :value="$pnlSign.$fmtPnl($stats['total_pnl'])"
            :meta="$stats['closed'].' closed (live)'"
        >
            <x-slot:icon>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" class="h-5 w-5">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 6v12m4-9.5c0-1.38-1.79-2.5-4-2.5s-4 1.12-4 2.5 1.79 2.5 4 2.5 4 1.12 4 2.5-1.79 2.5-4 2.5"/>
                </svg>
            </x-slot:icon>
        </x-stat-card>

        <x-stat-card
            label="Win Rate"
            :value="$winRate !== null ? $winRate.'%' : '—'"
            :meta="$resolvedClosed > 0 ? $stats['winners'].' of '.$resolvedClosed.' resolved' : 'Awaiting closed executions'"
        >
            <x-slot:icon>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" class="h-5 w-5">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M8 21h8m-4-4v4m6-18H6a2 2 0 0 0-2 2v4a4 4 0 0 0 4 4h.5m11-10v4a4 4 0 0 1-4 4H15M8 3v8a4 4 0 0 0 8 0V3"/>
                </svg>
            </x-slot:icon>
        </x-stat-card>

        <x-stat-card
            label="Avg Win / Loss"
            :value="$fmtPnl($stats['avg_win']).' / '.$fmtPnl($stats['avg_loss'])"
            :meta="'Best '.$fmtPnl($stats['best_pnl']).' · Worst '.$fmtPnl($stats['worst_pnl'])"
        >
            <x-slot:icon>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" class="h-5 w-5">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3 12l4-4 4 4 4-7 4 9 2-2"/>
                </svg>
            </x-slot:icon>
        </x-stat-card>
    </div>

    {{-- ───────── Insight row ───────── --}}
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        {{-- Win / Loss balance --}}
        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm lg:col-span-2">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h3 class="text-base font-semibold text-slate-900">Win / Loss balance</h3>
                    <p class="text-sm text-slate-500">Resolved closed executions in the live environment</p>
                </div>
                <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">
                    {{ $resolvedClosed }} resolved
                </span>
            </div>

            @if ($resolvedClosed === 0)
                <div class="mt-6 rounded-xl border border-dashed border-slate-300 bg-slate-50 px-6 py-10 text-center">
                    <p class="text-sm text-slate-500">No resolved closes yet — your win/loss balance will appear here once executions close.</p>
                </div>
            @else
                <div class="mt-6 space-y-4">
                    {{-- Bar --}}
                    <div class="flex h-3 w-full overflow-hidden rounded-full bg-slate-100">
                        <div class="h-full bg-gradient-to-r from-emerald-400 to-emerald-500" style="width: {{ $winnersPct }}%"></div>
                        <div class="h-full bg-gradient-to-r from-rose-400 to-rose-500" style="width: {{ $losersPct }}%"></div>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div class="rounded-xl border border-emerald-100 bg-emerald-50/50 p-4">
                            <div class="flex items-center justify-between">
                                <span class="flex items-center gap-2 text-sm font-medium text-emerald-700">
                                    <span class="h-2 w-2 rounded-full bg-emerald-500"></span> Winners
                                </span>
                                <span class="text-xs font-semibold text-emerald-700">{{ $winnersPct }}%</span>
                            </div>
                            <p class="mt-2 text-2xl font-semibold text-emerald-700">{{ $stats['winners'] }}</p>
                            <p class="text-xs text-emerald-700/80">Avg +{{ $fmtPnl($stats['avg_win']) }} · Best +{{ $fmtPnl($stats['best_pnl']) }}</p>
                        </div>
                        <div class="rounded-xl border border-rose-100 bg-rose-50/50 p-4">
                            <div class="flex items-center justify-between">
                                <span class="flex items-center gap-2 text-sm font-medium text-rose-700">
                                    <span class="h-2 w-2 rounded-full bg-rose-500"></span> Losers
                                </span>
                                <span class="text-xs font-semibold text-rose-700">{{ $losersPct }}%</span>
                            </div>
                            <p class="mt-2 text-2xl font-semibold text-rose-700">{{ $stats['losers'] }}</p>
                            <p class="text-xs text-rose-700/80">Avg {{ $fmtPnl($stats['avg_loss']) }} · Worst {{ $fmtPnl($stats['worst_pnl']) }}</p>
                        </div>
                    </div>
                </div>
            @endif
        </div>

        {{-- Activity mix donut --}}
        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <h3 class="text-base font-semibold text-slate-900">Activity mix</h3>
            <p class="text-sm text-slate-500">Lifecycle distribution</p>

            @php
                $size = 160; $stroke = 18; $r = ($size - $stroke) / 2; $cx = $cy = $size / 2;
                $circ = 2 * M_PI * $r; $offset = 0;
            @endphp

            <div class="mt-4 flex items-center gap-5">
                <div class="relative">
                    <svg viewBox="0 0 {{ $size }} {{ $size }}" class="h-36 w-36 -rotate-90">
                        <circle cx="{{ $cx }}" cy="{{ $cy }}" r="{{ $r }}" fill="none" stroke="#f1f5f9" stroke-width="{{ $stroke }}" />
                        @foreach ($segments as $seg)
                            @php
                                $portion = ($seg['value'] / $activityTotal);
                                $len = $portion * $circ;
                            @endphp
                            @if ($seg['value'] > 0)
                                <circle
                                    cx="{{ $cx }}" cy="{{ $cy }}" r="{{ $r }}"
                                    fill="none"
                                    stroke="{{ $seg['color'] }}"
                                    stroke-width="{{ $stroke }}"
                                    stroke-linecap="butt"
                                    stroke-dasharray="{{ number_format($len, 3, '.', '') }} {{ number_format($circ - $len, 3, '.', '') }}"
                                    stroke-dashoffset="{{ number_format(-$offset, 3, '.', '') }}"
                                />
                                @php $offset += $len; @endphp
                            @endif
                        @endforeach
                    </svg>
                    <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                        <span class="text-2xl font-semibold text-slate-900">{{ number_format($stats['total']) }}</span>
                        <span class="text-[11px] font-medium uppercase tracking-wider text-slate-500">Total</span>
                    </div>
                </div>

                <ul class="flex-1 space-y-1.5 text-sm">
                    @foreach ($segments as $seg)
                        <li class="flex items-center justify-between gap-3">
                            <span class="flex items-center gap-2 text-slate-600">
                                <span class="h-2 w-2 rounded-full" style="background: {{ $seg['color'] }}"></span>
                                {{ $seg['label'] }}
                            </span>
                            <span class="font-semibold text-slate-900 tabular-nums">{{ $seg['value'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>

    {{-- ───────── Recent executions ───────── --}}
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <header class="flex flex-col gap-3 border-b border-slate-100 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 class="text-base font-semibold text-slate-900">Recent executions</h3>
                <p class="text-sm text-slate-500">Your latest five live trades</p>
            </div>
            <a href="{{ route('executions.index') }}" wire:navigate class="inline-flex items-center gap-1.5 self-start text-sm font-semibold text-primary-600 hover:text-primary-700 sm:self-auto">
                View all
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
            </a>
        </header>

        @if ($recentExecutions->isEmpty())
            <x-empty-state
                title="Your dashboard is waiting"
                description="Plan and open your first execution to start building your performance picture."
            >
                <x-slot name="action">
                    <a href="{{ route('executions.create') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                        Plan an execution
                    </a>
                </x-slot>
            </x-empty-state>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50/60 text-xs uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-6 py-3 text-left font-semibold">Planned</th>
                            <th class="px-6 py-3 text-left font-semibold">Symbol</th>
                            <th class="px-6 py-3 text-left font-semibold">Market</th>
                            <th class="px-6 py-3 text-left font-semibold">Direction</th>
                            <th class="px-6 py-3 text-right font-semibold">P&amp;L</th>
                            <th class="px-6 py-3 text-left font-semibold">Status</th>
                            <th class="px-6 py-3 text-right font-semibold"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($recentExecutions as $e)
                            @php
                                $pnl    = $e->realized_pnl;
                                $isWin  = $pnl !== null && PnlCalculator::isWin((string) $pnl);
                                $isLoss = $pnl !== null && PnlCalculator::isLoss((string) $pnl);
                                $cls    = $isWin ? 'text-emerald-600' : ($isLoss ? 'text-rose-600' : 'text-slate-600');
                                $sign   = $isWin ? '+' : '';
                            @endphp
                            <tr class="transition hover:bg-slate-50/60">
                                <td class="whitespace-nowrap px-6 py-4 text-slate-500">{{ $e->planned_at->format('M j, H:i') }}</td>
                                <td class="px-6 py-4">
                                    <span class="font-semibold text-slate-900">{{ $e->symbol }}</span>
                                </td>
                                <td class="px-6 py-4 text-slate-500">{{ strtoupper($e->market->value) }}</td>
                                <td class="px-6 py-4"><x-direction-badge :direction="$e->direction" /></td>
                                <td class="whitespace-nowrap px-6 py-4 text-right tabular-nums">
                                    @if ($pnl !== null)
                                        <span class="font-semibold {{ $cls }}">{{ $sign.$fmtPnl((string) $pnl) }}</span>
                                    @else
                                        <span class="text-slate-300">—</span>
                                    @endif
                                </td>
                                <td class="px-6 py-4"><x-execution-status-badge :status="$e->status" /></td>
                                <td class="px-6 py-4 text-right">
                                    <a href="{{ route('executions.show', $e) }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-primary-600 hover:text-primary-700">
                                        Open
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
