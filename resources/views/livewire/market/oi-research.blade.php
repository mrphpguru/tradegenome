<div class="min-h-full">
    {{-- Top bar --}}
    <header class="sticky top-0 z-30 flex flex-wrap items-center justify-between gap-3 border-b border-slate-700 bg-slate-900 px-5 py-2.5">
        <div class="flex items-center gap-5">
            <a href="{{ route('oi-terminal') }}" class="text-xs text-slate-400 hover:text-slate-200">← Live Terminal</a>
            <span class="text-sm font-bold tracking-[0.25em] text-white">RESEARCH&nbsp;SCORECARD</span>
            <div class="flex min-w-0 items-center gap-1 overflow-x-auto rounded-lg bg-slate-800/70 p-1">{{-- swipes inside the bar, never widens the page (F49) --}}
                <button wire:click="setInstrument('')" @class(['rounded-md px-3 py-1 text-xs font-semibold transition', 'bg-white text-slate-900' => $instrument === '', 'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $instrument !== ''])>All</button>
                @foreach ($instruments as $i)
                    <button wire:click="setInstrument('{{ $i }}')" @class(['rounded-md px-3 py-1 text-xs font-semibold transition', 'bg-white text-slate-900' => $instrument === $i, 'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $instrument !== $i])>{{ $i }}</button>
                @endforeach
            </div>
        </div>
        <button wire:click="exportCsv" class="rounded-md bg-slate-800/70 px-3 py-1 text-xs font-medium text-slate-300 hover:bg-slate-700 hover:text-white">⬇ Export CSV</button>
    </header>

    <div class="space-y-3 p-5">
        @php($acc = fn ($v) => $v === null ? '—' : $v.'%')
        @php($tierBadge = fn ($t) => match ($t) {
            'High' => '<span class="rounded bg-emerald-500/15 px-1.5 py-0.5 text-[10px] font-bold uppercase text-emerald-300">High</span>',
            'Medium' => '<span class="rounded bg-amber-500/15 px-1.5 py-0.5 text-[10px] font-bold uppercase text-amber-300">Med</span>',
            default => '<span class="rounded bg-slate-600/30 px-1.5 py-0.5 text-[10px] font-bold uppercase text-slate-400">Low</span>',
        })
        {{-- Executive metrics --}}
        <section class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
            @php($exec = [
                ['Commentary', $card['components']['commentary']],
                ['Pattern', $card['components']['pattern']],
                ['Alert', $card['components']['alert']],
                ['Structure', $card['components']['structure']],
            ])
            @foreach ($exec as [$label, $val])
                <div class="rounded-xl border border-slate-700 bg-slate-900 p-4">
                    <div class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">{{ $label }} Accuracy</div>
                    <div @class([
                        'mt-1 text-3xl font-extrabold',
                        'text-emerald-400' => $val !== null && $val >= 60,
                        'text-amber-400' => $val !== null && $val >= 45 && $val < 60,
                        'text-rose-400' => $val !== null && $val < 45,
                        'text-slate-500' => $val === null,
                    ])>{{ $acc($val) }}</div>
                </div>
            @endforeach
            <div class="rounded-xl border border-indigo-500/40 bg-indigo-500/[0.08] p-4">
                <div class="text-[11px] font-semibold uppercase tracking-wider text-indigo-300">Overall Intelligence</div>
                <div @class(['mt-1 text-3xl font-extrabold', 'text-indigo-300' => $card['overall'] !== null, 'text-slate-500' => $card['overall'] === null])>{{ $acc($card['overall']) }}</div>
            </div>
        </section>

        {{-- Score formula (transparent) --}}
        <section class="rounded-xl border border-slate-700 bg-slate-900 px-4 py-3">
            <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Intelligence Score · weighted</span>
            <div class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-xs text-slate-400">
                @foreach ($card['weights'] as $key => $w)
                    <span class="capitalize">{{ $key }} <span class="text-slate-500">{{ $w }}%</span> → <span class="font-semibold text-slate-200">{{ $acc($card['components'][$key]) }}</span></span>
                @endforeach
            </div>
        </section>

        {{-- Market regime breakdown — where does the intelligence actually work? --}}
        <section class="overflow-hidden rounded-xl border border-amber-500/30 bg-amber-500/[0.04]">
            <div class="flex items-center justify-between border-b border-amber-500/20 px-4 py-2.5">
                <span class="text-[11px] font-semibold uppercase tracking-wider text-amber-300">Market Regime · where the score holds up</span>
                <span class="hidden text-[10px] text-amber-200/70 sm:inline">a high score over one regime is not validated intelligence</span>
            </div>
            @php($regimeTone = ['Trending Up' => 'text-emerald-300', 'Trending Down' => 'text-rose-300', 'Volatile' => 'text-amber-300', 'Range Bound' => 'text-sky-300', 'Low Volatility' => 'text-slate-300', 'Unknown' => 'text-slate-500'])
            <table class="min-w-full text-xs tabular-nums">
                <thead class="bg-slate-800 text-[10px] uppercase tracking-wider text-slate-400"><tr><th class="px-4 py-2 text-left">Regime</th><th class="px-4 py-2 text-right">Signals</th><th class="px-4 py-2 text-right">Scored</th><th class="px-4 py-2 text-right">Accuracy</th><th class="w-1/3"></th></tr></thead>
                <tbody>
                    @forelse ($card['regimes'] as $r)
                        <tr class="border-b border-slate-800/60">
                            <td class="px-4 py-1.5 font-semibold {{ $regimeTone[$r['regime']] ?? 'text-slate-300' }}">{{ $r['regime'] }}</td>
                            <td class="px-4 py-1.5 text-right text-slate-300">{{ $r['signals'] }}</td>
                            <td class="px-4 py-1.5 text-right text-slate-400">{{ $r['scored'] }}</td>
                            <td class="px-4 py-1.5 text-right font-bold @if($r['accuracy'] >= 60) text-emerald-400 @elseif($r['accuracy'] !== null && $r['accuracy'] < 45) text-rose-400 @else text-slate-300 @endif">{{ $r['accuracy'] !== null ? $r['accuracy'].'%' : '—' }}</td>
                            <td class="px-4 py-1.5 pl-2"><div class="h-1.5 overflow-hidden rounded-full bg-slate-800"><div class="h-full rounded-full bg-amber-400" style="width: {{ $r['accuracy'] ?? 0 }}%"></div></div></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-slate-500">No scored signals yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
            @if (count($card['regimes']) <= 1)
                <p class="border-t border-amber-500/20 px-4 py-2 text-[11px] text-amber-200/80">⚠ All evidence comes from a single regime — the score reflects this one market condition. Capture trending-up, range-bound, and volatile sessions before trusting it.</p>
            @endif
        </section>

        {{-- Regime coverage — where is data still missing? --}}
        <section class="rounded-xl border border-slate-700 bg-slate-900 p-4">
            <div class="mb-2 flex items-center justify-between">
                <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Market Regime Coverage</span>
                <span class="text-[10px] text-slate-500">need ≥ {{ $card['thresholds']['regime_sessions'] }} sessions per regime to trust a regime metric</span>
            </div>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
                @php($regimeTone2 = ['Trending Up' => 'text-emerald-300', 'Trending Down' => 'text-rose-300', 'Volatile' => 'text-amber-300', 'Range Bound' => 'text-sky-300', 'Low Volatility' => 'text-slate-300'])
                @foreach ($card['coverage'] as $cov)
                    <div @class(['rounded-lg border p-3', 'border-slate-700 bg-slate-800/40' => $cov['sufficient'], 'border-rose-500/30 bg-rose-500/[0.04]' => ! $cov['sufficient']])>
                        <div class="text-[11px] font-semibold {{ $regimeTone2[$cov['regime']] ?? 'text-slate-300' }}">{{ $cov['regime'] }}</div>
                        <div class="mt-0.5 flex items-baseline gap-1">
                            <span class="text-2xl font-extrabold text-white">{{ $cov['sessions'] }}</span>
                            <span class="text-[10px] text-slate-500">session{{ $cov['sessions'] === 1 ? '' : 's' }}</span>
                        </div>
                        @unless ($cov['sufficient'])
                            <div class="mt-0.5 text-[10px] font-medium text-rose-300/80">need {{ $card['thresholds']['regime_sessions'] - $cov['sessions'] }} more</div>
                        @endunless
                    </div>
                @endforeach
            </div>
        </section>

        <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
            {{-- Commentary analytics + calibration --}}
            <section class="rounded-xl border border-slate-700 bg-slate-900 p-4">
                <div class="mb-2 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Commentary · {{ $card['commentary']['total'] }} signals</div>
                @php($c = $card['commentary'])
                @php($incorrect = $c['scored'] - $c['correct'])
                @php($flat = $c['total'] - $c['scored'])
                <div class="grid grid-cols-3 gap-2 text-center">
                    <div><div class="text-[10px] uppercase tracking-wider text-emerald-400">Correct</div><div class="text-xl font-bold text-emerald-300">{{ $c['correct'] }}</div></div>
                    <div><div class="text-[10px] uppercase tracking-wider text-rose-400">Incorrect</div><div class="text-xl font-bold text-rose-300">{{ $incorrect }}</div></div>
                    <div><div class="text-[10px] uppercase tracking-wider text-slate-400">Flat/Neutral</div><div class="text-xl font-bold text-slate-300">{{ $flat }}</div></div>
                </div>
                <div class="mt-3 border-t border-slate-800 pt-2">
                    <div class="mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Confidence Calibration</div>
                    <table class="w-full text-xs">
                        <thead class="text-[10px] uppercase tracking-wider text-slate-500"><tr><th class="text-left">Bucket</th><th class="text-right">Signals</th><th class="text-right">Accuracy</th><th class="w-1/3"></th></tr></thead>
                        <tbody>
                            @foreach ($card['confidenceBuckets'] as $b)
                                @php($thin = $b['scored'] < $card['thresholds']['confidence_bucket_scored'])
                                <tr>
                                    <td class="py-1 font-medium text-slate-300">{{ $b['label'] }}</td>
                                    <td class="py-1 text-right text-slate-400">{{ $b['count'] }}</td>
                                    <td class="py-1 text-right font-bold @if($b['accuracy'] >= 60) text-emerald-400 @elseif($b['accuracy'] !== null && $b['accuracy'] < 45) text-rose-400 @else text-slate-300 @endif">
                                        {{ $b['accuracy'] !== null ? $b['accuracy'].'%' : '—' }}@if($b['accuracy'] !== null && $thin)<span class="ml-0.5 text-amber-400" title="only {{ $b['scored'] }} scored — below {{ $card['thresholds']['confidence_bucket_scored'] }}">*</span>@endif
                                    </td>
                                    <td class="py-1 pl-2"><div class="h-1.5 overflow-hidden rounded-full bg-slate-800"><div @class(['h-full rounded-full', 'bg-indigo-500' => ! $thin, 'bg-indigo-500/40' => $thin]) style="width: {{ $b['accuracy'] ?? 0 }}%"></div></div></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="mt-1 text-[10px] text-slate-500">Are higher-confidence reads actually more accurate? A rising column = calibrated. <span class="text-amber-400">*</span> = fewer than {{ $card['thresholds']['confidence_bucket_scored'] }} scored, not yet reliable.</p>
                </div>
            </section>

            {{-- Pattern analytics --}}
            <section class="overflow-hidden rounded-xl border border-slate-700 bg-slate-900">
                <div class="flex items-center justify-between border-b border-slate-700 px-4 py-2.5">
                    <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Top Patterns</span>
                    <span class="text-[10px] text-slate-500">≥ {{ $card['thresholds']['pattern_occurrences'] }} occ to trust · Conf tier by sample</span>
                </div>
                <table class="min-w-full text-xs tabular-nums">
                    <thead class="bg-slate-800 text-[10px] uppercase tracking-wider text-slate-400"><tr><th class="px-3 py-2 text-left">Pattern</th><th class="px-3 py-2 text-right">Occ</th><th class="px-3 py-2 text-center">Conf</th><th class="px-3 py-2 text-right">Win</th><th class="px-3 py-2 text-right">Expectancy</th></tr></thead>
                    <tbody>
                        @forelse ($card['patternRows'] as $p)
                            <tr class="border-b border-slate-800/60 odd:bg-white/[0.015]">
                                <td @class(['px-3 py-1.5 font-medium', 'text-emerald-300' => $p['direction'] === 'bull', 'text-rose-300' => $p['direction'] === 'bear'])>{{ $p['name'] }}</td>
                                <td class="px-3 py-1.5 text-right text-slate-300">{{ $p['occurrences'] }}</td>
                                <td class="px-3 py-1.5 text-center">{!! $tierBadge($p['tier']) !!}</td>
                                <td class="px-3 py-1.5 text-right font-bold @if($p['winClose'] >= 55) text-emerald-400 @elseif($p['winClose'] !== null && $p['winClose'] < 45) text-rose-400 @else text-slate-300 @endif">{{ $p['winClose'] !== null ? $p['winClose'].'%' : '—' }}</td>
                                <td @class(['px-3 py-1.5 text-right font-medium', 'text-emerald-400' => $p['expectancy'] > 0, 'text-rose-400' => $p['expectancy'] < 0, 'text-slate-500' => ! $p['expectancy']])>{{ $p['expectancy'] !== null ? ($p['expectancy'] > 0 ? '+' : '').$p['expectancy'].'%' : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-3 py-6 text-center text-slate-500">Not enough samples yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
        </div>

        <div class="grid grid-cols-1 gap-3 lg:grid-cols-3">
            {{-- Alert analytics --}}
            <section class="overflow-hidden rounded-xl border border-slate-700 bg-slate-900">
                <div class="border-b border-slate-700 px-4 py-2.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Alert Effectiveness</div>
                <table class="min-w-full text-xs tabular-nums">
                    <thead class="bg-slate-800 text-[10px] uppercase tracking-wider text-slate-400"><tr><th class="px-3 py-2 text-left">Alert</th><th class="px-3 py-2 text-right">Occ</th><th class="px-3 py-2 text-center">Conf</th><th class="px-3 py-2 text-right">Success</th><th class="px-3 py-2 text-right">Avg</th></tr></thead>
                    <tbody>
                        @forelse ($card['alertRows'] as $a)
                            <tr class="border-b border-slate-800/60 odd:bg-white/[0.015]">
                                <td @class(['px-3 py-1.5 font-medium', 'text-emerald-300' => $a['direction'] === 'bull', 'text-rose-300' => $a['direction'] === 'bear'])>{{ $a['name'] }}</td>
                                <td class="px-3 py-1.5 text-right text-slate-300">{{ $a['occurrences'] }}</td>
                                <td class="px-3 py-1.5 text-center">{!! $tierBadge($a['tier']) !!}</td>
                                <td class="px-3 py-1.5 text-right font-bold text-slate-200">{{ $a['winClose'] !== null ? $a['winClose'].'%' : '—' }}</td>
                                <td @class(['px-3 py-1.5 text-right', 'text-emerald-400' => $a['avgClose'] > 0, 'text-rose-400' => $a['avgClose'] < 0, 'text-slate-500' => ! $a['avgClose']])>{{ $a['avgClose'] !== null ? ($a['avgClose'] > 0 ? '+' : '').$a['avgClose'].'%' : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-3 py-6 text-center text-slate-500">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>

            {{-- Structure analytics --}}
            <section class="overflow-hidden rounded-xl border border-slate-700 bg-slate-900">
                <div class="border-b border-slate-700 px-4 py-2.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Market Structure</div>
                <table class="min-w-full text-xs tabular-nums">
                    <thead class="bg-slate-800 text-[10px] uppercase tracking-wider text-slate-400"><tr><th class="px-3 py-2 text-left">Structure</th><th class="px-3 py-2 text-right">Occ</th><th class="px-3 py-2 text-center">Conf</th><th class="px-3 py-2 text-right">Win</th><th class="px-3 py-2 text-right">Avg Close</th></tr></thead>
                    <tbody>
                        @forelse ($card['structureRows'] as $st)
                            <tr class="border-b border-slate-800/60 odd:bg-white/[0.015]">
                                <td @class(['px-3 py-1.5 font-medium', 'text-emerald-300' => $st['direction'] === 'bull', 'text-rose-300' => $st['direction'] === 'bear'])>{{ $st['name'] }}</td>
                                <td class="px-3 py-1.5 text-right text-slate-300">{{ $st['occurrences'] }}</td>
                                <td class="px-3 py-1.5 text-center">{!! $tierBadge($st['tier']) !!}</td>
                                <td class="px-3 py-1.5 text-right font-bold text-slate-200">{{ $st['winClose'] !== null ? $st['winClose'].'%' : '—' }}</td>
                                <td @class(['px-3 py-1.5 text-right', 'text-emerald-400' => $st['avgClose'] > 0, 'text-rose-400' => $st['avgClose'] < 0, 'text-slate-500' => ! $st['avgClose']])>{{ $st['avgClose'] !== null ? ($st['avgClose'] > 0 ? '+' : '').$st['avgClose'].'%' : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-3 py-6 text-center text-slate-500">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>

            {{-- Intelligence trend --}}
            <section class="overflow-hidden rounded-xl border border-slate-700 bg-slate-900">
                <div class="border-b border-slate-700 px-4 py-2.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Intelligence Trend</div>
                <table class="min-w-full text-xs tabular-nums">
                    <thead class="bg-slate-800 text-[10px] uppercase tracking-wider text-slate-400"><tr><th class="px-3 py-2 text-left">Month</th><th class="px-3 py-2 text-right">Signals</th><th class="px-3 py-2 text-right">Accuracy</th></tr></thead>
                    <tbody>
                        @forelse ($card['trend'] as $t)
                            <tr class="border-b border-slate-800/60 odd:bg-white/[0.015]">
                                <td class="px-3 py-1.5 font-medium text-slate-200">{{ \Illuminate\Support\Carbon::parse($t['month'].'-01')->format('M Y') }}</td>
                                <td class="px-3 py-1.5 text-right text-slate-300">{{ $t['signals'] }}</td>
                                <td class="px-3 py-1.5 text-right font-bold text-indigo-300">{{ $t['accuracy'] !== null ? $t['accuracy'].'%' : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-3 py-6 text-center text-slate-500">—</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
        </div>
    </div>
</div>
