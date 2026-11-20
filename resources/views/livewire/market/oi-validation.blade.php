<div class="min-h-full">
    {{-- Top bar --}}
    <header class="sticky top-0 z-30 flex flex-wrap items-center justify-between gap-3 border-b border-slate-700 bg-slate-900 px-5 py-2.5">
        <div class="flex items-center gap-5">
            <a href="{{ route('oi-terminal') }}" class="text-xs text-slate-400 hover:text-slate-200">← Live Terminal</a>
            <span class="text-sm font-bold tracking-[0.25em] text-white">COMMENTARY&nbsp;ACCURACY</span>
            <div class="flex min-w-0 items-center gap-1 overflow-x-auto rounded-lg bg-slate-800/70 p-1">{{-- swipes inside the bar, never widens the page (F49) --}}
                @foreach ($instruments as $i)
                    <button wire:click="setInstrument('{{ $i }}')" @class([
                        'rounded-md px-3 py-1 text-xs font-semibold transition',
                        'bg-white text-slate-900' => $instrument === $i,
                        'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $instrument !== $i,
                    ])>{{ $i }}</button>
                @endforeach
            </div>
        </div>
        <span class="text-[11px] text-slate-500">Signal vs realized session move · persisted data</span>
    </header>

    <div class="space-y-3 p-5">
        {{-- Accuracy tiles --}}
        <section class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-xl border border-slate-700 bg-slate-900 p-4">
                <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Commentary Accuracy</div>
                <div @class([
                    'mt-1 text-3xl font-extrabold',
                    'text-emerald-400' => ($accuracy['accuracy'] ?? 0) >= 60,
                    'text-amber-400' => ($accuracy['accuracy'] ?? 0) >= 45 && ($accuracy['accuracy'] ?? 0) < 60,
                    'text-rose-400' => $accuracy['accuracy'] !== null && $accuracy['accuracy'] < 45,
                    'text-slate-500' => $accuracy['accuracy'] === null,
                ])>{{ $accuracy['accuracy'] !== null ? $accuracy['accuracy'].'%' : '—' }}</div>
                <div class="text-[11px] text-slate-500">{{ $accuracy['correct'] }} / {{ $accuracy['scored'] }} directional calls</div>
            </div>
            <div class="rounded-xl border border-slate-700 bg-slate-900 p-4">
                <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">High-Confidence (≥70%)</div>
                <div class="mt-1 text-3xl font-extrabold text-slate-100">{{ $accuracy['highConfAccuracy'] !== null ? $accuracy['highConfAccuracy'].'%' : '—' }}</div>
                <div class="text-[11px] text-slate-500">accuracy when conviction is high</div>
            </div>
            <div class="rounded-xl border border-slate-700 bg-slate-900 p-4">
                <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Signals</div>
                <div class="mt-1 text-3xl font-extrabold text-slate-100">{{ $accuracy['total'] }}</div>
                <div class="text-[11px] text-slate-500">{{ $accuracy['scored'] }} directional · {{ $accuracy['total'] - $accuracy['scored'] }} neutral/pending</div>
            </div>
            <div class="rounded-xl border border-slate-700 bg-slate-900 p-4">
                <div class="mb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Filter</div>
                <div class="flex gap-1">
                    @foreach (['all' => 'All', 'Correct' => 'Correct', 'Incorrect' => 'Wrong'] as $val => $lbl)
                        <button wire:click="$set('result', '{{ $val }}')" @class([
                            'rounded px-2 py-1 text-xs font-semibold',
                            'bg-white text-slate-900' => $result === $val,
                            'bg-slate-800 text-slate-300 hover:text-white' => $result !== $val,
                        ])>{{ $lbl }}</button>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- Research table --}}
        <section class="overflow-hidden rounded-xl border border-slate-700 bg-slate-900">
            <div class="border-b border-slate-700 px-4 py-2.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Signal Outcomes · {{ $instrument }}</div>
            <div class="max-h-[70vh] overflow-auto">
                <table class="min-w-full text-xs tabular-nums">
                    <thead class="sticky top-0 z-10 bg-slate-800 text-[11px] font-semibold uppercase tracking-wider text-slate-300">
                        <tr>
                            <th class="px-4 py-2 text-left">Date</th>
                            <th class="px-4 py-2 text-left">Time</th>
                            <th class="px-4 py-2 text-left">Commentary</th>
                            <th class="px-4 py-2 text-right">Conf</th>
                            <th class="px-4 py-2 text-right">Bull/Bear</th>
                            <th class="px-4 py-2 text-right">+30m</th>
                            <th class="px-4 py-2 text-right">Close</th>
                            <th class="px-4 py-2 text-right">Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $o)
                            <tr class="border-b border-slate-800/60 odd:bg-white/[0.015] hover:bg-slate-800/50">
                                <td class="px-4 py-1.5 text-slate-300">{{ \Illuminate\Support\Carbon::parse($o->date)->format('d M') }}</td>
                                <td class="px-4 py-1.5 font-mono text-slate-200">{{ $o->time }}</td>
                                <td @class(['px-4 py-1.5 font-medium', 'text-emerald-300' => $o->expectation === 'bull', 'text-rose-300' => $o->expectation === 'bear', 'text-amber-300' => $o->expectation === 'neutral'])>{{ $o->headline }}</td>
                                <td class="px-4 py-1.5 text-right text-slate-300">{{ $o->confidence }}%</td>
                                <td class="px-4 py-1.5 text-right text-slate-400"><span class="text-emerald-400">{{ $o->bull }}</span>/<span class="text-rose-400">{{ $o->bear }}</span></td>
                                <td @class(['px-4 py-1.5 text-right', 'text-emerald-400' => $o->ret30 > 0, 'text-rose-400' => $o->ret30 < 0, 'text-slate-500' => ! $o->ret30])>{{ $o->ret30 !== null ? ($o->ret30 > 0 ? '+' : '').$o->ret30.'%' : '—' }}</td>
                                <td @class(['px-4 py-1.5 text-right font-medium', 'text-emerald-400' => $o->retClose > 0, 'text-rose-400' => $o->retClose < 0, 'text-slate-500' => ! $o->retClose])>{{ $o->retClose !== null ? ($o->retClose > 0 ? '+' : '').$o->retClose.'%' : '—' }}</td>
                                <td class="px-4 py-1.5 text-right">
                                    <span @class([
                                        'rounded px-1.5 py-0.5 text-[11px] font-bold',
                                        'bg-emerald-500/20 text-emerald-300' => $o->result === 'Correct',
                                        'bg-rose-500/20 text-rose-300' => $o->result === 'Incorrect',
                                        'bg-slate-700 text-slate-400' => ! in_array($o->result, ['Correct', 'Incorrect'], true),
                                    ])>{{ $o->result }}</span>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="px-4 py-8 text-center text-sm text-slate-500">No commentary snapshots yet. Run <code class="font-mono text-slate-400">market:backfill-commentary</code> or let capture + snapshots accrue.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t border-slate-800 px-4 py-2 text-[11px] text-slate-500">Result scores the bull/bear read against the move to session close (0.1% deadband). Neutral calls aren't scored directionally. Descriptive backtest, not a recommendation.</div>
        </section>
    </div>
</div>
