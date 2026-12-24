{{-- Strategy control panel (mockup 115, owner 14 Dec 2026), inside an approved draft's card. Phase 1: Test now + runs + result + history. --}}
@php
    $pending = $runs->contains(fn ($r) => in_array($r->status->value, ['queued', 'running'], true));
    $irMarket = $version->ir['market'] ?? '';
    $canTest = isset($markets[$irMarket]);
@endphp
<div class="space-y-4" @if ($pending) wire:poll.10s @endif>
    <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <div class="rounded-xl border border-slate-200 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Test now</h3>
            <p class="mt-0.5 text-xs text-slate-500">Runs on the T40 within minutes. Fees, 1,000 random same-risk runs, and on the official test the sealed last 2 months and a second market.</p>
            @if ($canTest)
                <div class="mt-3 flex flex-wrap items-end gap-2">
                    <div>
                        <label for="test-period" class="block text-xs text-slate-500">Period</label>
                        <select id="test-period" wire:model.live="testPeriod" class="{{ $input }}">
                            @foreach ($periods as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label for="test-market" class="block text-xs text-slate-500">Market</label>
                        <select id="test-market" wire:model="testMarket" class="{{ $input }}">
                            @foreach ($markets as $k => [$name, $second])
                                <option value="{{ $k === $irMarket ? '' : $k }}">{{ $name }}{{ $k === $irMarket ? ' (the rule\'s market)' : '' }} @if ($second) · 2nd {{ $markets[$second][0] }}@endif</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($testPeriod === 'custom')
                        <div>
                            <label for="test-from" class="block text-xs text-slate-500">From</label>
                            <input id="test-from" type="date" wire:model="testFrom" min="2026-01-01" class="{{ $input }}">
                        </div>
                        <div>
                            <label for="test-to" class="block text-xs text-slate-500">To</label>
                            <input id="test-to" type="date" wire:model="testTo" min="2026-01-01" class="{{ $input }}">
                        </div>
                    @endif
                    <button type="button" class="{{ $btnMain }}" wire:click="testNow" wire:loading.attr="disabled">▶ Test now</button>
                </div>
                <p class="mt-2 text-xs text-slate-500">Our data: CoinDCX 1-minute candles from Jan 2026 (gold from 9 Jan). Only “All our data” gives the official verdict, once per version and market. Explore runs stop where the sealed 2 months begin and never change the verdict. A full 1 year opens in Jan 2027.</p>
            @else
                <p class="mt-2 text-sm text-slate-700">This rule is for {{ strtoupper($irMarket) }}. We have no test data for it in the bench yet (only CoinDCX gold, silver, crude and natural gas).</p>
            @endif
        </div>

        <div class="rounded-xl border border-slate-200 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Result</h3>
            @if ($official)
                @php $res = $official->result; $badge = \App\Domain\PublicLab\DTOs\LabStrategyPage::badge(['code' => $res['verdict'] ?? null, 'words' => '']); @endphp
                <p class="mt-1 text-sm text-slate-700">
                    @if ($badge)<span class="mr-1 inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $verdictTone($res['verdict'] ?? null) }}">{{ $badge['text'] }}</span>@endif
                    on {{ $res['trades'] ?? 0 }} trades, {{ $r1($res['net_r'] ?? null) }} R after costs.
                    @if (isset($res['sealed']['trades'])) Sealed months: {{ $res['sealed']['trades'] }} trades, {{ $r1($res['sealed']['net_r'] ?? null) }} R.@endif
                    @if (isset($res['second_market']['net_r'])) {{ $markets[$res['second_market']['market'] ?? ''][0] ?? ($res['second_market']['market_name'] ?? 'Second market') }}: {{ $r1($res['second_market']['net_r']) }} R.@endif
                </p>
                @if ($res['verdict_basis'] ?? null)<p class="mt-1 text-xs text-slate-500">{{ $res['verdict_basis'] }}</p>@endif
                @if (! empty($tradeLists[$official->id]))
                    <button type="button" x-data x-on:click="$dispatch('open-modal', 'run-trades-{{ $official->id }}')" class="{{ $btn }} mt-2">Open the full result: each trade</button>
                @endif
            @else
                <p class="mt-1 text-sm text-slate-500">No official test yet. Run “All our data” to get the verdict.</p>
            @endif
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200">
        <div class="flex items-center justify-between border-b border-slate-100 bg-slate-50/50 px-4 py-2">
            <h3 class="text-sm font-semibold text-slate-900">Test runs</h3>
            <span class="text-xs text-slate-500">{{ $pending ? 'Checking every 10 s' : 'Newest first' }}</span>
        </div>
        @if ($runs->isEmpty())
            <p class="px-4 py-3 text-sm text-slate-500">None yet.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-slate-500">
                        <tr>
                            <th class="whitespace-nowrap px-3 py-2 font-medium">Run</th><th class="whitespace-nowrap px-3 py-2 font-medium">Market · period</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Trades</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Won</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">R net</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Beats random</th>
                            <th class="whitespace-nowrap px-3 py-2 font-medium">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($runs as $r)
                            @php $res = $r->result ?? []; @endphp
                            <tr wire:key="run{{ $r->id }}">
                                <td class="whitespace-nowrap px-3 py-2 text-slate-700">{{ $ist($r->created_at) }}</td>
                                <td class="min-w-28 px-3 py-2 text-slate-700">{{ $markets[$r->market][0] ?? $r->market }} · {{ $r->isOfficial() ? 'all data' : (isset($res['from_ms'], $res['to_ms']) ? \App\Domain\Strategy\Support\BacktestNumbers::testDay($res['from_ms'], false, 'j M').'–'.\App\Domain\Strategy\Support\BacktestNumbers::testDay($res['to_ms'], true, 'j M') : ($r->period === 'custom' ? $r->from_date?->format('j M').'–'.$r->to_date?->format('j M') : $r->period)) }}@unless ($r->isOfficial()) <span class="block text-xs text-slate-500">explore · sealed 2 months left out · no verdict</span>@endunless</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ $res['trades'] ?? '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ isset($res['win_pct']) ? $res['win_pct'].' %' : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums {{ ($res['net_r'] ?? 0) < 0 ? 'text-rose-600' : (($res['net_r'] ?? 0) > 0 ? 'text-emerald-600' : '') }}">{{ array_key_exists('net_r', $res) ? $r1($res['net_r']) : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ isset($res['random_beaten_pct']) ? $res['random_beaten_pct'].' %' : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2">
                                    <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $runPill[$r->status->value] }}" @if ($r->error) title="{{ $r->error }}" @endif>{{ $r->status->label() }}</span>
                                    @if ($r->status->value === 'done' && ($res['trades'] ?? 0) < 10) <span class="block text-xs text-slate-500">few trades</span>@endif
                                    @if (! empty($tradeLists[$r->id]))
                                        <button type="button" x-data x-on:click="$dispatch('open-modal', 'run-trades-{{ $r->id }}')" class="mt-1 block text-xs font-medium text-primary-600 hover:text-primary-700">Each trade ›</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if (collect($paper)->contains(fn ($p) => $p['stage'] !== null))
        <div class="overflow-hidden rounded-xl border border-slate-200">
            <div class="flex items-center justify-between border-b border-slate-100 bg-slate-50/50 px-4 py-2">
                <h3 class="text-sm font-semibold text-slate-900">Backtest vs paper</h3><span class="text-xs text-slate-500">same fees</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-slate-500"><tr>
                        <th class="whitespace-nowrap px-3 py-2 font-medium">Track</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Trades</th>
                        <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Won</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Avg R</th>
                        <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Total R</th>
                    </tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($paper as $p)
                            @continue($p['stage'] === null)
                            @php $bt = $p['backtest'] ?? []; $pr = $p['record']['summary'] ?? null; $name = $markets[$p['market']][0] ?? $p['market']; @endphp
                            <tr wire:key="bvp-{{ $p['market'] }}">
                                <td class="px-3 py-2 text-slate-700">{{ $name }} backtest (all data)</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $bt['trades'] ?? '—' }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ isset($bt['win_pct']) ? $bt['win_pct'].' %' : '—' }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ ! empty($bt['trades']) ? $r1(round($bt['net_r'] / $bt['trades'], 2)) : '—' }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $r1($bt['net_r'] ?? null) }}</td>
                            </tr>
                            <tr wire:key="bvp2-{{ $p['market'] }}">
                                <td class="px-3 py-2 text-slate-700">{{ $name }} paper{{ isset($p['record']['since']) ? ' since '.\Carbon\CarbonImmutable::parse($p['record']['since'])->timezone('Asia/Kolkata')->format('j M') : '' }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $pr['trades'] ?? 0 }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ isset($pr['win_pct']) ? $pr['win_pct'].' %' : '—' }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $r1($pr['avg_r'] ?? null) }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $r1($pr['net_r'] ?? null) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="border-t border-slate-100 px-4 py-2 text-xs text-slate-500">Paper counts closed trades only, after the same fees as the backtest.</p>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <div class="space-y-4">
            <div class="rounded-xl border border-slate-200 px-4 py-3">
                <h3 class="text-sm font-semibold text-slate-900">Paper trade</h3>
                <p class="mt-0.5 text-xs text-slate-500">Sentinel takes every setup on paper on candle close and sends the Telegram cards. No money. Opens on a market once its official test has run; a verdict is not required.</p>
                @if ($paper === [])
                    <p class="mt-2 text-sm text-slate-500">Run the official test (All our data) first.</p>
                @else
                    <ul class="mt-2 divide-y divide-slate-100">
                        @foreach ($paper as $p)
                            @php $on = $p['stage']?->value === 'paper'; @endphp
                            <li class="flex flex-wrap items-center justify-between gap-2 py-2" wire:key="pp-{{ $p['market'] }}">
                                <span class="text-sm text-slate-900">{{ $markets[$p['market']][0] ?? $p['market'] }}
                                    @if ($p['stage'])<span class="ml-1 inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $on ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-700' }}">{{ $p['stage']->label() }}</span>@endif
                                </span>
                                @if ($on)
                                    <button type="button" class="{{ $btn }}" wire:click="paper('{{ $p['market'] }}', false)">Pause paper</button>
                                @else
                                    <button type="button" class="{{ $btnMain }}" wire:click="paper('{{ $p['market'] }}', true)">{{ $p['stage'] ? 'Restart paper trading' : 'Start paper trading' }}</button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
            <div class="rounded-xl border border-dashed border-slate-200 px-4 py-3 text-slate-500">
                <h3 class="text-sm font-semibold">Live alerts, One-click, Auto</h3>
                <p class="mt-1 text-sm">Coming next, in that order, after paper trades build up. They go through the Auto trade page with your PIN.</p>
            </div>
        </div>
        <div class="overflow-hidden rounded-xl border border-slate-200">
            <div class="border-b border-slate-100 bg-slate-50/50 px-4 py-2"><h3 class="text-sm font-semibold text-slate-900">History</h3></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($history as $h)
                    <li class="px-4 py-2 text-slate-700"><span class="text-slate-500">{{ $ist($h['at']) }} · {{ $h['who'] }} ·</span> {{ $h['what'] }}</li>
                @endforeach
            </ul>
        </div>
    </div>

    @foreach ($runs as $r)
        @continue(empty($tradeLists[$r->id]))
        @php $list = $tradeLists[$r->id]; @endphp
        <x-modal name="run-trades-{{ $r->id }}" maxWidth="2xl">
            <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                <h3 class="text-sm font-semibold text-slate-900">{{ $markets[$r->market][0] ?? $r->market }} · {{ $r->isOfficial() ? 'all data' : 'explore' }} · {{ count($list) }} trades</h3>
                <button type="button" x-on:click="$dispatch('close-modal', 'run-trades-{{ $r->id }}')" class="rounded-lg px-2 py-1 text-sm text-slate-500 hover:bg-slate-50" aria-label="Close">✕</button>
            </div>
            <div class="max-h-[70vh] overflow-auto">
                <table class="w-full text-sm">
                    <thead class="sticky top-0 bg-white text-left text-xs text-slate-500"><tr>
                        <th class="whitespace-nowrap px-3 py-2 font-medium">#</th><th class="whitespace-nowrap px-3 py-2 font-medium">Entry (IST)</th>
                        <th class="whitespace-nowrap px-3 py-2 font-medium">Side</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">R net</th>
                        <th class="whitespace-nowrap px-3 py-2 font-medium">How it ended</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Entry</th>
                        <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Stop</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Exit</th>
                    </tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($list as $i => $t)
                            <tr wire:key="rt{{ $r->id }}-{{ $i }}">
                                <td class="px-3 py-2 font-mono tabular-nums text-slate-500">{{ $i + 1 }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-slate-700">@if ($t['story'])<a href="{{ $t['story']['path'] }}" @if ($t['story']['port']) data-port="{{ $t['story']['port'] }}" @endif target="_blank" rel="noopener" class="{{ $t['story']['port'] ? 'tg-viewer-link' : '' }} font-medium text-primary-600 hover:text-primary-700" title="Open this trade's Story on the chart">{{ $t['when'] }} ↗</a>@else{{ $t['when'] }}@endif</td>
                                <td class="px-3 py-2 text-slate-700">{{ $t['side'] }}</td>
                                @php $v = $t['r'] ?? $t['inr'] ?? 0; @endphp
                                <td class="px-3 py-2 text-right font-mono tabular-nums {{ $v < 0 ? 'text-rose-600' : ($v > 0 ? 'text-emerald-600' : '') }}">{{ $t['r'] !== null ? $r1($t['r']) : ($v < 0 ? '−' : '+').'₹'.\App\Domain\StrategyCompiler\Blocks\IrRenderer::inr(abs(round($v))) }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-slate-700">{{ $t['ended'] }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $t['entry'] }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $t['stop'] }}</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $t['exit'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="border-t border-slate-100 px-5 py-2 text-xs text-slate-500">After fees. Tap a trade's time to open its Story on the chart, step by step.</p>
        </x-modal>
    @endforeach
    <script>
        (() => { if (location.protocol === "http:") document.querySelectorAll("a.tg-viewer-link[data-port]").forEach(a => { const u = new URL(a.getAttribute("href"), location.href); a.href = `http://${location.hostname}:${a.dataset.port}/${u.search}`; }); })();
    </script>
</div>
