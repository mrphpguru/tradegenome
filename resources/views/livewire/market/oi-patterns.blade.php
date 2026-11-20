<div class="min-h-full">
    {{-- Top bar --}}
    <header class="sticky top-0 z-30 flex flex-wrap items-center justify-between gap-3 border-b border-slate-700 bg-slate-900 px-5 py-2.5">
        <div class="flex items-center gap-5">
            <a href="{{ route('oi-terminal') }}" class="text-xs text-slate-400 hover:text-slate-200">← Live Terminal</a>
            <span class="text-sm font-bold tracking-[0.25em] text-white">PATTERN&nbsp;LIBRARY</span>
            <div class="flex min-w-0 items-center gap-1 overflow-x-auto rounded-lg bg-slate-800/70 p-1">{{-- swipes inside the bar, never widens the page (F49) --}}
                <button wire:click="setInstrument('')" @class(['rounded-md px-3 py-1 text-xs font-semibold transition', 'bg-white text-slate-900' => $instrument === '', 'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $instrument !== ''])>All</button>
                @foreach ($instruments as $i)
                    <button wire:click="setInstrument('{{ $i }}')" @class(['rounded-md px-3 py-1 text-xs font-semibold transition', 'bg-white text-slate-900' => $instrument === $i, 'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $instrument !== $i])>{{ $i }}</button>
                @endforeach
            </div>
        </div>
        <span class="text-[11px] text-slate-500">Validated OI patterns from replay history</span>
    </header>

    <div class="grid grid-cols-1 gap-3 p-5 lg:grid-cols-3">
        {{-- Pattern table --}}
        <section class="overflow-hidden rounded-xl border border-slate-700 bg-slate-900 lg:col-span-2">
            <div class="border-b border-slate-700 px-4 py-2.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Patterns {{ $instrument ? '· '.$instrument : '· all instruments' }}</div>
            <div class="overflow-auto">
                <table class="min-w-full text-xs tabular-nums">
                    <thead class="bg-slate-800 text-[11px] font-semibold uppercase tracking-wider text-slate-300">
                        <tr>
                            <th class="cursor-pointer px-4 py-2 text-left hover:text-white" wire:click="sortBy('name')">Pattern</th>
                            <th class="cursor-pointer px-3 py-2 text-right hover:text-white" wire:click="sortBy('occurrences')">Occ</th>
                            <th class="cursor-pointer px-3 py-2 text-right hover:text-white" wire:click="sortBy('win30')">Win 30m</th>
                            <th class="cursor-pointer px-3 py-2 text-right hover:text-white" wire:click="sortBy('winClose')">Win Close</th>
                            <th class="px-3 py-2 text-right">Avg 30m</th>
                            <th class="cursor-pointer px-3 py-2 text-right hover:text-white" wire:click="sortBy('avgClose')">Avg Close</th>
                            <th class="cursor-pointer px-3 py-2 text-right hover:text-white" wire:click="sortBy('lastSeen')">Last Seen</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($summary as $p)
                            <tr wire:click="select('{{ $p['name'] }}')" @class([
                                'cursor-pointer border-b border-slate-800/60 hover:bg-slate-800/50',
                                'bg-amber-500/10' => $detail && $detail['stat']['name'] === $p['name'],
                                'odd:bg-white/[0.015]' => ! ($detail && $detail['stat']['name'] === $p['name']),
                            ])>
                                <td class="px-4 py-2">
                                    <span @class(['font-semibold', 'text-emerald-300' => $p['direction'] === 'bull', 'text-rose-300' => $p['direction'] === 'bear', 'text-amber-300' => $p['direction'] === 'neutral'])>{{ $p['name'] }}</span>
                                </td>
                                <td class="px-3 py-2 text-right font-medium text-slate-200">{{ $p['occurrences'] }}</td>
                                <td class="px-3 py-2 text-right text-slate-300">{{ $p['win30'] !== null ? $p['win30'].'%' : '—' }}</td>
                                <td @class(['px-3 py-2 text-right font-bold', 'text-emerald-400' => $p['winClose'] >= 55, 'text-rose-400' => $p['winClose'] !== null && $p['winClose'] < 45, 'text-slate-300' => $p['winClose'] !== null && $p['winClose'] >= 45 && $p['winClose'] < 55, 'text-slate-500' => $p['winClose'] === null])>{{ $p['winClose'] !== null ? $p['winClose'].'%' : '—' }}</td>
                                <td @class(['px-3 py-2 text-right', 'text-emerald-400' => $p['avg30'] > 0, 'text-rose-400' => $p['avg30'] < 0, 'text-slate-500' => ! $p['avg30']])>{{ $p['avg30'] !== null ? ($p['avg30'] > 0 ? '+' : '').$p['avg30'].'%' : '—' }}</td>
                                <td @class(['px-3 py-2 text-right font-medium', 'text-emerald-400' => $p['avgClose'] > 0, 'text-rose-400' => $p['avgClose'] < 0, 'text-slate-500' => ! $p['avgClose']])>{{ $p['avgClose'] !== null ? ($p['avgClose'] > 0 ? '+' : '').$p['avgClose'].'%' : '—' }}</td>
                                <td class="px-3 py-2 text-right text-slate-400">{{ $p['lastSeen'] ? $p['lastSeen']->timezone('Asia/Kolkata')->format('d M H:i') : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-8 text-center text-sm text-slate-500">No pattern occurrences yet. Run <code class="font-mono text-slate-400">market:detect-patterns</code>.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Detail --}}
        <section class="rounded-xl border border-slate-700 bg-slate-900 p-4">
            @if ($detail)
                @php($d = $detail['def'])
                @php($st = $detail['stat'])
                <div @class(['text-lg font-bold', 'text-emerald-300' => $d->direction === 'bull', 'text-rose-300' => $d->direction === 'bear', 'text-amber-300' => $d->direction === 'neutral'])>{{ $d->name }}</div>
                <p class="mt-1 text-xs leading-relaxed text-slate-300">{{ $d->description }}</p>
                <div class="mt-2 flex flex-wrap gap-1.5">
                    @foreach ($d->conditions as $cond)
                        <span class="rounded bg-slate-800 px-2 py-0.5 text-[11px] text-slate-300">{{ $cond }}</span>
                    @endforeach
                </div>
                <div class="mt-3 grid grid-cols-3 gap-2 border-t border-slate-800 pt-3 text-center">
                    <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Occ</div><div class="text-lg font-bold text-white">{{ $st['occurrences'] }}</div></div>
                    <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Win Close</div><div class="text-lg font-bold text-white">{{ $st['winClose'] !== null ? $st['winClose'].'%' : '—' }}</div></div>
                    <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Avg Close</div><div @class(['text-lg font-bold', 'text-emerald-400' => $st['avgClose'] > 0, 'text-rose-400' => $st['avgClose'] < 0, 'text-slate-300' => ! $st['avgClose']])>{{ $st['avgClose'] !== null ? ($st['avgClose'] > 0 ? '+' : '').$st['avgClose'].'%' : '—' }}</div></div>
                    <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Win 30m</div><div class="text-sm font-semibold text-slate-200">{{ $st['win30'] !== null ? $st['win30'].'%' : '—' }}</div></div>
                    <div><div class="text-[10px] uppercase tracking-wider text-emerald-400">Avg MFE</div><div class="text-sm font-semibold text-emerald-300">{{ $st['avgMfe'] !== null ? '+'.$st['avgMfe'].'%' : '—' }}</div></div>
                    <div><div class="text-[10px] uppercase tracking-wider text-rose-400">Avg MAE</div><div class="text-sm font-semibold text-rose-300">{{ $st['avgMae'] !== null ? $st['avgMae'].'%' : '—' }}</div></div>
                </div>
                <div class="mt-3 border-t border-slate-800 pt-2">
                    <div class="mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Recent occurrences → replay</div>
                    <div class="max-h-72 space-y-1 overflow-auto">
                        @foreach ($detail['occurrences'] as $o)
                            <a href="{{ route('oi-terminal.replay', ['instrument' => $o->instrument, 'date' => $o->trade_date->toDateString(), 'time' => $o->captured_at->timezone('Asia/Kolkata')->format('H:i')]) }}"
                                class="flex items-center gap-2 rounded px-2 py-1 text-xs hover:bg-slate-800">
                                <span class="font-mono text-slate-300">{{ $o->captured_at->timezone('Asia/Kolkata')->format('d M H:i') }}</span>
                                <span class="text-slate-500">{{ $o->instrument }}</span>
                                <span @class(['ml-auto', 'text-emerald-400' => (float) $o->ret_close > 0, 'text-rose-400' => (float) $o->ret_close < 0, 'text-slate-500' => ! (float) $o->ret_close])>{{ $o->ret_close !== null ? ((float) $o->ret_close > 0 ? '+' : '').$o->ret_close.'%' : '—' }}</span>
                                <span @class([
                                    'rounded px-1.5 py-0.5 text-[10px] font-bold',
                                    'bg-emerald-500/20 text-emerald-300' => $o->result === 'Correct',
                                    'bg-rose-500/20 text-rose-300' => $o->result === 'Incorrect',
                                    'bg-slate-800 text-slate-500' => ! in_array($o->result, ['Correct', 'Incorrect'], true),
                                ])>{{ $o->result }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>
            @else
                <div class="flex h-full min-h-48 items-center justify-center text-center text-sm text-slate-500">Select a pattern to see its conditions, statistics, and recent occurrences.</div>
            @endif
        </section>
    </div>
</div>
