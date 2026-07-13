<div wire:poll.30s class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Scheduler Health</h1>
            <p class="text-sm text-slate-500">Is the pipeline firing? Inferred from the freshest artifact each job writes. As of {{ $asOf->format('d M H:i') }} IST.</p>
        </div>
        <div class="flex items-center gap-2">
            <span @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
                'border border-slate-200 bg-slate-50 text-slate-600' => ! $anyMarketOpen,
                'border border-emerald-200 bg-emerald-50 text-emerald-700' => $anyMarketOpen && $healthy,
                'border border-rose-200 bg-rose-50 text-rose-700' => $anyMarketOpen && ! $healthy,
            ])>{{ ! $anyMarketOpen ? 'Markets closed' : ($healthy ? 'Jobs firing' : 'A job has stalled') }}</span>
        </div>
    </div>

    {{-- Config gates --}}
    <div class="flex flex-wrap gap-2">
        @foreach ($gates as $name => $on)
            <span @class([
                'inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs font-medium',
                'border-emerald-200 bg-emerald-50 text-emerald-700' => $on,
                'border-amber-200 bg-amber-50 text-amber-700' => ! $on,
            ])>
                <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $on, 'bg-amber-500' => ! $on])></span>
                {{ $name }} = {{ $on ? 'on' : 'off' }}
            </span>
        @endforeach
    </div>

    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead>
                <tr class="border-b border-slate-100 text-[11px] uppercase tracking-wide text-slate-400">
                    <th class="px-4 py-2.5 font-medium">Job</th>
                    <th class="px-4 py-2.5 font-medium">Cadence</th>
                    <th class="px-4 py-2.5 font-medium">Last activity</th>
                    <th class="px-4 py-2.5 font-medium text-right">Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($jobs as $j)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-4 py-3">
                            <div class="font-medium text-slate-800">{{ $j['label'] }}</div>
                            <div class="font-mono text-[11px] text-slate-400">{{ $j['command'] }}</div>
                        </td>
                        <td class="px-4 py-3 text-xs text-slate-500">{{ $j['cadence'] }}</td>
                        <td class="px-4 py-3 text-slate-700">
                            {{ $j['lastAt']?->format('d M H:i') ?? 'never' }}
                            @if ($j['age'] !== null)<span class="text-xs text-slate-400"> · {{ $j['age'] }}m ago</span>@endif
                        </td>
                        <td class="px-4 py-3 text-right">
                            <span @class([
                                'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold',
                                'bg-emerald-50 text-emerald-700' => $j['status'] === 'firing',
                                'bg-rose-50 text-rose-700' => $j['status'] === 'stalled',
                                'bg-amber-50 text-amber-700' => $j['status'] === 'waiting',
                                'bg-slate-100 text-slate-500' => $j['status'] === 'idle',
                            ])>{{ ucfirst($j['status']) }}</span>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <p class="text-[11px] text-slate-400">Firing = fresh artifact within {{ \App\Domain\MarketData\Services\SchedulerHealth::STALE_MINUTES }} min while a market is open. Stalled = open market, no recent artifact. Waiting = daily job hasn’t run yet today. Idle = markets closed.</p>
</div>
