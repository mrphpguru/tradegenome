{{-- The approved strategy's tests, paper and history (mockups 115, 125): what is running now stays open, the rest folds. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;

    $pending = $runs->contains(fn ($r) => in_array($r->status->value, ['queued', 'running'], true));
    $irMarket = $version->ir['market'] ?? '';
    $canTest = isset($markets[$irMarket]);
    $crypto = in_array($irMarket, ['xau', 'xag', 'cl', 'ng', 'btc', 'eth'], true);
@endphp
<div class="space-y-3" @if ($pending) wire:poll.3s @endif>
    <section class="{{ $card }}" aria-labelledby="runs-h">
        <div class="flex min-h-12 items-center justify-between gap-2 border-b border-slate-100 px-4">
            <h2 id="runs-h" class="text-sm font-semibold text-slate-900">Backtests</h2>
            </div>
        @if (! $family && $waiting = $runs->last(fn ($r) => in_array($r->status->value, ['queued', 'running'], true)))
            <x-tg.test-wait :run="$waiting" :market="RuleDraftList::marketName($waiting->market)" :name="$version->ir['name'] ?? ''" class="border-b border-slate-100" wire:key="wait-{{ $waiting->id }}" />
        @endif
        @if ($runs->isEmpty())<p class="px-4 py-3 text-sm text-slate-500">None yet.</p>@endif
        <ul class="divide-y divide-slate-100">
            @foreach ($runs as $r)
                @php
                    $res = \App\Domain\Strategy\Support\TestRunTrades::tested($r);
                    $rn = $runNumbers[$r->id] ?? null;
                    $badge = $r->isOfficial() ? \App\Domain\PublicLab\DTOs\LabStrategyPage::badge(['code' => $res['verdict'] ?? null, 'words' => '']) : null;
                    $span = isset($res['from_ms'], $res['to_ms']) ? \App\Domain\Strategy\Support\BacktestNumbers::testDay($res['from_ms'], false, 'j M').'–'.\App\Domain\Strategy\Support\BacktestNumbers::testDay($res['to_ms'], true, 'j M') : ($r->period === 'custom' ? $r->from_date?->format('j M').'–'.$r->to_date?->format('j M') : $r->period);
                @endphp
                <li class="px-4 py-2.5 text-sm" wire:key="run{{ $r->id }}">
                    <div class="flex items-baseline justify-between gap-3">
                        <p class="min-w-0 font-medium text-slate-900">{{ RuleDraftList::marketName($r->market) }}, {{ $r->isOfficial() ? 'all our data' : $span }}</p>
                        @if ($rn)<p class="shrink-0 font-mono tabular-nums {{ $tone($rn['net']) }}">{{ RuleDraftList::money($rn['net'], $rn['unit']) }}</p>
                        @else<span class="inline-flex shrink-0 items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $runPill[$r->status->value] }}">{{ $r->status->label() }}</span>@endif
                    </div>
                    <div class="flex items-center justify-between gap-3 text-xs text-slate-500">
                        <p class="min-w-0">{{ $ist($r->created_at) }}@if ($rn) · {{ $rn['trades'] }} {{ \Illuminate\Support\Str::plural('trade', $rn['trades']) }}@if ($rn['won'] !== null) · {{ $rn['won'] }}% won @endif @endif @if (isset($res['random_beaten_pct'])) · beats {{ $res['random_beaten_pct'] }}% of random runs @endif</p>
                        @if (! empty($tradeLists[$r->id]) && $runs->count() > 1)<button type="button" x-data x-on:click="$dispatch('open-modal', 'run-trades-{{ $r->id }}')" class="min-h-11 shrink-0 text-xs font-medium text-primary-600 hover:text-primary-700 sm:min-h-8">Trades ›</button>@endif
                    </div>
                    @if ($r->error)<p class="mt-1 text-xs text-rose-700">{{ $r->error }}</p>@endif
                    @unless ($r->isOfficial())<p class="mt-0.5 text-xs text-slate-500">A look at part of the data: no verdict.</p>@endunless
                    @if ($r->isOfficial() && $rn)
                        <p class="mt-1 text-xs text-slate-500">@if (($badge['text'] ?? '') !== '')<span class="mr-1 inline-flex items-center rounded-md px-2 py-0.5 font-medium {{ $verdictTone($res['verdict']) }}">{{ $badge['text'] }}</span>@endif{{ isset($res['money']) ? 'No verdict yet for option rules: the result is money after charges.' : ($res['verdict_basis'] ?? '') }}
                            @if (isset($res['sealed']['trades'])) Last 2 months, kept unseen: {{ $res['sealed']['trades'] }} trades, {{ $r1($res['sealed']['net_r'] ?? null) }} R.@endif
                            @if (isset($res['second_market']['net_r'])) Same rule on {{ RuleDraftList::marketName($res['second_market']['market'] ?? null) }}: {{ $r1($res['second_market']['net_r']) }} R.@endif</p>
                    @endif
                </li>
            @endforeach
        </ul>
        <details class="group border-t border-slate-100" @if ($testPeriod !== 'all' || $testMarket !== '') open @endif>
            <summary class="{{ $foldHead }} font-medium">{{ $runs->isEmpty() ? 'Test it' : 'Test another market or period' }} {!! $chev !!}</summary>
            <div class="px-4 pb-4">
            @if ($canTest)
                <div class="grid grid-cols-1 gap-2">
                    <div>
                        <label for="test-period" class="block text-xs text-slate-500">Period</label>
                        <select id="test-period" wire:model.live="testPeriod" class="{{ $input }} w-full">
                            @foreach ($periods as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label for="test-market" class="block text-xs text-slate-500">Market</label>
                        <select id="test-market" wire:model="testMarket" class="{{ $input }} w-full">
                            @foreach ($markets as $k => [$name, $second])
                                <option value="{{ $k === $irMarket ? '' : $k }}">{{ RuleDraftList::marketName($k) }}{{ $k === $irMarket ? ', the rule\'s own' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($testPeriod === 'custom')
                        <div>
                            <label for="test-from" class="block text-xs text-slate-500">From</label>
                            <input id="test-from" type="date" wire:model="testFrom" min="2026-01-01" class="{{ $input }} w-full">
                        </div>
                        <div>
                            <label for="test-to" class="block text-xs text-slate-500">To</label>
                            <input id="test-to" type="date" wire:model="testTo" min="2026-01-01" class="{{ $input }} w-full">
                        </div>
                    @endif
                    <button type="button" class="{{ $btnMain }}" wire:click="testNow" wire:loading.attr="disabled">▶ Test now</button>
                </div>
                <p class="mt-2 text-xs text-slate-500">{{ $crypto ? 'CoinDCX 1-minute candles.' : 'Our own recorded market data.' }} “All our data” is the official test and runs once per version and market. Shorter tests leave out the last 2 months.</p>
            @else
                <p class="text-sm text-slate-700">We have no test data for {{ strtoupper($irMarket) }} yet.</p>
            @endif
            </div>
        </details>
    </section>

    <section class="{{ $card }}" aria-labelledby="paper-h">
        <div class="flex min-h-12 items-center border-b border-slate-100 px-4"><h2 id="paper-h" class="text-sm font-semibold text-slate-900">Paper trading</h2></div>
        @if ($paper === [])
            <p class="px-4 py-3 text-sm text-slate-500">Opens after the backtest on all our data.</p>
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($paper as $p)
                    @php $on = $p['stage']?->value === 'paper'; $ps = $p['record']['summary'] ?? []; $n = (int) ($ps['trades'] ?? 0); $inr = ($p['record']['unit'] ?? null) === 'inr'; @endphp
                    <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-4 py-2 text-sm" wire:key="pp-{{ $p['market'] }}">
                        <div class="min-w-0">
                            <p class="text-slate-900">{{ RuleDraftList::marketName($p['market']) }} <span class="text-slate-500">· {{ $on ? 'running' : ($p['stage'] ? 'paused' : 'not started') }}</span></p>
                            @if ($p['stage'])<p class="text-xs text-slate-500">{{ $n }} of {{ $paperGoal }} trades @if ($n) · {{ round($ps['win_pct'] ?? 0) }}% won · <span class="font-mono {{ $tone($inr ? ($ps['net_inr'] ?? 0) : ($ps['net_r'] ?? 0)) }}">{{ RuleDraftList::money((float) ($inr ? ($ps['net_inr'] ?? 0) : ($ps['net_r'] ?? 0)), $inr ? '₹' : 'R') }}</span>@endif</p>@endif
                        </div>
                        @if ($on)<button type="button" class="{{ $btn }}" wire:click="paper('{{ $p['market'] }}', false)">Pause</button>
                        @elseif ($p['stage'] || $p['market'] !== $canPaper)<button type="button" class="{{ $btn }}" wire:click="paper('{{ $p['market'] }}', true)">{{ $p['stage'] ? 'Start again' : 'Start paper' }}</button>@endif
                    </li>
                @endforeach
            </ul>
        @endif
        <p class="border-t border-slate-100 px-4 py-2 text-xs text-slate-500">No real money. Every trade comes to Telegram. Live opens later, with your PIN.</p>
    </section>

    <details class="{{ $fold }}">
        <summary class="{{ $foldHead }}"><span>History</span><span class="flex items-center gap-2 text-xs font-normal text-slate-500">{{ count($history) }} {{ \Illuminate\Support\Str::plural('step', count($history)) }} {!! $chev !!}</span></summary>
        <ul class="divide-y divide-slate-100 border-t border-slate-100 text-sm">
            @foreach ($history as $h)
                <li class="px-4 py-2 text-slate-700">{{ $h['what'] }}<p class="text-xs text-slate-500">{{ $ist($h['at']) }} · {{ $h['who'] }}</p></li>
            @endforeach
        </ul>
    </details>

    @foreach ($runs as $r)
        @continue(empty($tradeLists[$r->id]))
        @php $list = $tradeLists[$r->id]; @endphp
        <x-modal name="run-trades-{{ $r->id }}" maxWidth="2xl">
            <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                <h3 class="text-sm font-semibold text-slate-900">{{ RuleDraftList::marketName($r->market) }} · {{ $r->isOfficial() ? 'all data' : 'explore' }} · {{ count($list) }} trades</h3>
                <button type="button" x-on:click="$dispatch('close-modal', 'run-trades-{{ $r->id }}')" class="rounded-lg px-2 py-1 text-sm text-slate-500 hover:bg-slate-50" aria-label="Close">✕</button>
            </div>
            <div class="max-h-[70vh] overflow-auto" x-data="{ only: '' }" x-on:trades-show.window="if ($event.detail.run === {{ $r->id }}) only = $event.detail.only">
                <div class="flex gap-2 px-4 py-2" role="group" aria-label="Which trades">
                    @foreach (['' => 'All '.count($list), 'win' => 'Won '.count(array_filter($list, fn ($t) => ($t['r'] ?? $t['inr'] ?? 0) > 0)), 'loss' => 'Lost '.count(array_filter($list, fn ($t) => ($t['r'] ?? $t['inr'] ?? 0) < 0))] as $k => $label)
                        <button type="button" x-on:click="only = '{{ $k }}'" x-bind:aria-pressed="only === '{{ $k }}'" x-bind:class="only === '{{ $k }}' ? 'bg-primary-50 text-primary-700' : 'text-slate-600 hover:bg-slate-50'" class="min-h-11 rounded-lg px-3 text-sm font-medium sm:min-h-9">{{ $label }}</button>
                    @endforeach
                </div>
                <table class="w-full text-sm">
                    <thead class="sticky top-0 bg-white text-left text-xs text-slate-500"><tr>
                        <th class="whitespace-nowrap px-3 py-2 font-medium">#</th><th class="whitespace-nowrap px-3 py-2 font-medium">Entry (IST)</th>
                        <th class="whitespace-nowrap px-3 py-2 font-medium">Side</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Net</th>
                        <th class="whitespace-nowrap px-3 py-2 font-medium">How it ended</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Entry</th>
                        <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Stop</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Exit</th>
                    </tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($list as $i => $t)
                            @php $v = $t['r'] ?? $t['inr'] ?? 0; @endphp
                            <tr wire:key="rt{{ $r->id }}-{{ $i }}" x-show="only === '' || only === '{{ $v > 0 ? 'win' : ($v < 0 ? 'loss' : 'flat') }}'">
                                <td class="px-3 py-2 font-mono tabular-nums text-slate-500">{{ $i + 1 }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-slate-700">@if ($t['story'])<a href="{{ $t['story']['path'] }}" @if ($t['story']['port']) data-port="{{ $t['story']['port'] }}" @endif target="_blank" rel="noopener" class="{{ $t['story']['port'] ? 'tg-viewer-link' : '' }} font-medium text-primary-600 hover:text-primary-700" title="Open this trade's Story on the chart">{{ $t['when'] }} ↗</a>@else{{ $t['when'] }}@endif</td>
                                <td class="px-3 py-2 text-slate-700">{{ $t['side'] }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums {{ $v < 0 ? 'text-rose-600' : ($v > 0 ? 'text-emerald-600' : '') }}">{{ $t['r'] !== null ? $r1($t['r']) : ($v < 0 ? '−' : '+').'₹'.\App\Domain\StrategyCompiler\Blocks\IrRenderer::inr(abs(round($v))) }}</td>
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
