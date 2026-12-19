{{-- The factory's verdict on this draft (SB-4 P3): readings tested, before / after costs, cost vs stop, open a reading. --}}
<div @if ($waiting) wire:poll.3s @endif>
    @php
        $pill = ['passed' => 'bg-emerald-50 text-emerald-700', 'promising' => 'bg-amber-50 text-amber-800', 'failed' => 'bg-rose-50 text-rose-700'];
        $word = ['passed' => 'Passed', 'promising' => 'Promising', 'failed' => 'Failed'];
        $r = fn ($x) => $x === null ? '–' : (($x > 0 ? '+' : '').number_format((float) $x, 1).' R');
    @endphp
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="verdict-h">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/50 px-5 py-3">
            <h2 id="verdict-h" class="text-sm font-semibold text-slate-900">Factory test: every reading on our data</h2>
            <div class="flex flex-wrap items-center gap-2">
                @if ($v)<span class="rounded-md px-2 py-0.5 text-xs font-semibold {{ $pill[$v['result']] ?? '' }}">{{ $word[$v['result']] ?? $v['result'] }}</span>@endif
                <button type="button" wire:click="testAgain" @disabled($waiting) class="inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50 disabled:opacity-50">{{ $waiting ? 'Testing… about 30 s' : ($v ? 'Test again' : 'Test all readings') }}</button>
            </div>
        </div>
        <div class="space-y-3 px-5 py-4">
            @if (! $v)
                <p class="text-sm text-slate-600">Not tested yet. "Test all readings" runs this rule and its standard variations (both sides, 2 R target, 1 ATR stop) on all our data, the sealed months once.</p>
            @else
                <p class="text-sm text-slate-700">{{ ucfirst($v['reason'] ?? '') }}.@if (isset($v['made_ms'])) <span class="text-slate-400">Tested {{ \Illuminate\Support\Carbon::createFromTimestampMs($v['made_ms'])->setTimezone('Asia/Kolkata')->format('j M H:i') }} IST · {{ $v['tries'] }} {{ $v['tries'] === 1 ? 'reading' : 'readings' }}, the bar rises with each.</span>@endif</p>
                @if (! empty($v['final']))
                    @php $f = $v['final']; @endphp
                    <p class="text-sm text-slate-600">Best: <b class="text-slate-900">{{ $v['best']['label'] ?? '' }}</b> · all data {{ $f['trades'] }} trades ({{ $f['buys'] ?? '?' }} buys, {{ $f['sells'] ?? '?' }} sells) · <b>{{ $r($f['gross_r'] ?? null) }}</b> before costs, <b>{{ $r($f['net_r']) }}</b> after · sealed months {{ $r($f['sealed']['net_r'] ?? null) }}@if (! empty($f['second_market'])) · {{ $f['second_market']['market_name'] }} {{ $r($f['second_market']['net_r']) }}@endif</p>
                    @if (($f['cost_share'] ?? 0) >= 0.25)
                        <p class="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-800">Costs decide this one: half the trades risk under {{ rtrim(rtrim(number_format((float) $f['stop_pts'], 2), '0'), '.') }} points and each costs about {{ rtrim(rtrim(number_format((float) $f['cost_pts'], 2), '0'), '.') }}, so a trade starts {{ number_format((float) $f['cost_share'], 2) }} R behind.</p>
                    @endif
                @endif
                <div class="overflow-x-auto rounded-xl border border-slate-200">
                    <table class="w-full min-w-[40rem] text-sm">
                        <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                            <tr><th class="px-3 py-2">Reading</th><th class="px-3 py-2 text-right">Buys / sells</th><th class="px-3 py-2 text-right">Before costs</th><th class="px-3 py-2 text-right">After costs</th><th class="px-3 py-2 text-right">Beats random</th><th class="px-3 py-2 text-right">Cost / stop</th><th class="px-3 py-2 text-right">Fidelity</th><th class="px-3 py-2"></th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($v['readings'] ?? [] as $row)
                                <tr @class(['bg-primary-50/40' => ($v['best']['key'] ?? null) === $row['key']])>
                                    <td class="px-3 py-2 text-slate-800"><b>{{ $row['key'] }}</b> · {{ $row['label'] }}@if (($row['market'] ?? '') !== '') <span class="text-slate-400">({{ strtoupper($row['market']) }})</span>@endif</td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $row['buys'] ?? '–' }} / {{ $row['sells'] ?? '–' }}</td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $r($row['gross_r'] ?? null) }}</td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $r($row['net_r']) }}</td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $row['random_beaten_pct'] === null ? '–' : $row['random_beaten_pct'].' %' }}</td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ isset($row['cost_share']) ? number_format((float) $row['cost_share'], 2).' R' : '–' }}</td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ ($row['fidelity'] ?? null) === null ? '–' : $row['fidelity'].'/100' }}</td>
                                    <td class="px-3 py-2 text-right"><button type="button" wire:click="open('{{ $row['key'] }}')" class="rounded-lg border border-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50">Open</button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (! empty($v['fidelity']['examples']))
                    @php $fd = $v['fidelity']; @endphp
                    {{-- SB-4 P4: does the best reading trade like the video's own examples? --}}
                    <div class="space-y-2 rounded-xl border border-slate-200 px-3 py-2">
                        <p class="text-sm text-slate-700"><b>Fidelity</b> ·
                            @if ($fd['best'] === null)
                                unknown: none of the video's {{ $fd['examples'] }} example trades is on data we have.
                            @else
                                {{ $fd['best'] }}/100 on {{ $fd['placed'] }} of the video's {{ $fd['examples'] }} example trades (60 or more = trades like the video).
                            @endif
                        </p>
                        <ul class="space-y-1 text-xs text-slate-600">
                            @foreach ($fd['rows'] ?? [] as $e)
                                <li>
                                    @php $sec = (function ($at) { $p = array_map('intval', explode(':', (string) $at)); return count($p) === 2 ? $p[0] * 60 + $p[1] : null; })($e['at'] ?? ''); @endphp
                                    @if ($sec !== null && $sourceUrl)<a href="{{ $sourceUrl }}&t={{ $sec }}s" target="_blank" rel="noopener" class="font-medium text-primary-700 hover:underline">{{ $e['at'] }}</a>@else<span class="font-medium">{{ $e['at'] }}</span>@endif
                                    · {{ $e['symbol'] }} {{ $e['side'] === 'long' ? 'buy' : 'sell' }}{{ $e['date'] ? ' on '.$e['date'] : '' }} ·
                                    @if (($e['status'] ?? '') === 'placed')
                                        <b>{{ $e['score'] }}/100</b>@if (! empty($e['our'])) · ours: {{ $e['our']['side'] === 'long' ? 'buy' : 'sell' }} at {{ rtrim(rtrim((string) $e['our']['entry'], '0'), '.') }} ({{ $e['our']['status'] }})@else · {{ $e['why'] ?? '' }}@endif
                                    @else
                                        not placed: {{ $e['why'] ?? '' }}
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if (! empty($fd['question']))<p class="rounded-lg bg-amber-50 px-2 py-1.5 text-sm text-amber-800">{{ $fd['question'] }}</p>@endif
                    </div>
                @endif
                <p class="text-xs text-slate-500">Readings on the development months (the sealed last 2 months are kept for the best one). "Open" loads that reading into the builder below; saving makes it this draft's rule.</p>
                @foreach ($v['skipped'] ?? [] as $s)
                    <p class="text-xs text-slate-500">Not tested: {{ $s['key'] }} · {{ $s['label'] }} ({{ implode('; ', $s['errors']) }})</p>
                @endforeach
            @endif
        </div>
    </section>
</div>
