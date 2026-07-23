<div wire:poll.30s class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Scheduler Health</h1>
            <p class="text-sm text-slate-500">Every scheduled job on the site — read live from the schedule. {{ $total }} registered. As of {{ $asOf->format('d M H:i') }} IST.</p>
        </div>
        <span @class([
            'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
            'border border-slate-200 bg-slate-50 text-slate-600' => ! $anyMarketOpen,
            'border border-emerald-200 bg-emerald-50 text-emerald-700' => $anyMarketOpen && $healthy,
            'border border-rose-200 bg-rose-50 text-rose-700' => $anyMarketOpen && ! $healthy,
        ])>{{ ! $anyMarketOpen ? 'Markets closed' : ($healthy ? 'Pipeline firing' : 'A job has stalled') }}</span>
    </div>

    {{-- Config gates — a job reading "Disabled" below is off because one of these is off, by design. --}}
    <div class="flex flex-wrap gap-2">
        @foreach ($gates as $name => $on)
            <span @class([
                'inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs font-medium',
                'border-emerald-200 bg-emerald-50 text-emerald-700' => $on,
                'border-slate-200 bg-slate-50 text-slate-500' => ! $on,
            ])>
                <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $on, 'bg-slate-400' => ! $on])></span>
                {{ $name }} = {{ $on ? 'on' : 'off' }}
            </span>
        @endforeach
    </div>

    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="w-full text-left text-sm">
            <thead>
                <tr class="border-b border-slate-100 text-[11px] uppercase tracking-wide text-slate-400">
                    <th class="px-4 py-2.5 font-medium">Job</th>
                    <th class="px-4 py-2.5 font-medium">Schedule</th>
                    <th class="px-4 py-2.5 font-medium">Next run (IST)</th>
                    <th class="px-4 py-2.5 text-right font-medium">Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($jobs as $j)
                    <tr @class(['border-b border-slate-50 last:border-0', 'bg-rose-50/40' => $j['status'] === 'stalled'])>
                        <td class="px-4 py-3">
                            <div class="font-mono text-[12px] font-medium text-slate-800">{{ $j['command'] }}</div>
                            @if ($j['description'])
                                <div class="text-[11px] text-slate-400">{{ $j['description'] }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <span class="font-mono text-[11px] text-slate-500">{{ $j['cron'] }}</span>
                            <span class="text-[10px] text-slate-300">{{ $j['timezone'] }}</span>
                            @if ($j['lastAt'])<div class="text-[11px] text-emerald-600">last artifact {{ $j['lastAt'] }}</div>@endif
                        </td>
                        <td class="px-4 py-3 text-slate-600">{{ $j['enabled'] ? ($j['nextRun'] ?? '—') : '—' }}</td>
                        <td class="px-4 py-3 text-right">
                            <span @class([
                                'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold',
                                'bg-emerald-50 text-emerald-700' => $j['status'] === 'firing',
                                'bg-rose-50 text-rose-700' => $j['status'] === 'stalled',
                                'bg-amber-50 text-amber-700' => $j['status'] === 'waiting',
                                'bg-slate-100 text-slate-500' => $j['status'] === 'disabled',
                                'bg-sky-50 text-sky-700' => $j['status'] === 'scheduled',
                            ])>{{ ucfirst($j['status']) }}</span>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <p class="text-[11px] leading-relaxed text-slate-400">
        <span class="font-semibold">Doctrine:</span> this table is the real schedule — every <span class="font-mono">Schedule::command()</span> in <span class="font-mono">routes/console.php</span> appears here automatically.
        <span class="font-semibold text-emerald-600">Firing</span> = minute job producing fresh data (open market).
        <span class="font-semibold text-rose-600">Stalled</span> = should be producing but isn’t.
        <span class="font-semibold text-amber-600">Waiting</span> = minute job, market closed.
        <span class="font-semibold text-sky-600">Scheduled</span> = enabled, next run shown.
        <span class="font-semibold text-slate-500">Disabled</span> = its config gate is off (see chips above) — not a fault.
    </p>
</div>
