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
                        @if ($o = \App\Domain\Strategy\Support\PaperRecord::open($p['record'] ?? null))
                            <div class="w-full rounded-lg border border-slate-200 px-3 py-2">
                                <p class="flex flex-wrap items-baseline justify-between gap-x-3 text-slate-900"><span>{{ $on ? 'Open now' : 'Open when it was paused' }}, day {{ $o['day'] }}</span>@if ($o['net'] !== null)<span class="font-mono font-semibold {{ $tone($o['net']) }}">{{ RuleDraftList::money($o['net'], '₹') }}</span>@endif</p>
                                <p class="mt-0.5 text-xs text-slate-500">Since {{ $o['since']->format('D j M, H:i') }} · last look {{ $o['looked']->format('j M, H:i') }} IST</p>
                                @if ($o['legs'])@include('livewire.admin.partials.leg-lines', ['legs' => $o['legs']])@else<ul class="mt-1 text-xs text-slate-600">@foreach ($o['words'] as $w)<li>{{ $w }}</li>@endforeach</ul>@endif
                                @if (! $on)<p class="mt-1 text-xs text-slate-500">Start again goes on with this trade, from where it stopped.</p>@endif
                            </div>
                        @endif
                        @if ($s = $p['seconds'] ?? null)
                            <div class="w-full pt-1">
                                @if ($s['open'])<p class="text-xs text-slate-600">{{ $s['open']['live'] ? 'A trade is open and checked every second' : 'A trade is open, waiting for its live prices' }}@if ($s['open']['live'] && $s['open']['net'] !== null): <span class="font-mono {{ $tone($s['open']['net']) }}">{{ RuleDraftList::money($s['open']['net'], '₹') }}</span> at the last look @endif</p>@endif
                                @if ($s['trades'])
                                    <div class="max-h-64 overflow-y-auto">
                                        <table class="mt-1 w-full text-xs">
                                            <caption class="pb-1 text-left text-slate-600">{{ $s['trades'] === 1 ? 'The same trade' : 'The same '.$s['trades'].' trades' }}, checked two ways</caption>
                                            <thead class="text-slate-500"><tr><th scope="col" class="py-1 text-left font-medium">Day</th><th scope="col" class="py-1 text-right font-medium">Every minute</th><th scope="col" class="py-1 text-right font-medium">Every second</th></tr></thead>
                                            <tbody class="divide-y divide-slate-100 border-t border-slate-200">
                                                <tr class="font-semibold"><th scope="row" class="py-1.5 text-left text-slate-900">Total</th>@foreach (['minute', 'second'] as $k)<td class="py-1.5 text-right font-mono tabular-nums {{ $tone($s[$k]) }}">{{ RuleDraftList::money($s[$k], '₹') }}</td>@endforeach</tr>
                                                @foreach ($s['rows'] as $row)
                                                    <tr><th scope="row" class="py-1.5 text-left font-normal text-slate-700">{{ $row['day'] }}</th>@foreach (['minute', 'second'] as $k)<td class="py-1.5 text-right font-mono tabular-nums {{ $tone($row[$k]) }}">{{ RuleDraftList::money($row[$k], '₹') }}</td>@endforeach</tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            </div>
                        @endif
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
        @include('livewire.admin.partials.run-trades', ['r' => $r, 'list' => $tradeLists[$r->id]])
    @endforeach
    @if ($own && ($set['rows'] ?? []))
        @include('livewire.admin.partials.run-trades', ['r' => $own, 'list' => $set['rows'], 'listId' => $shownStage.'-'.$own->id, 'listName' => $shownStage === 'live' ? 'live' : 'on paper'])
    @endif
    <script>
        (() => { if (location.protocol === "http:") document.querySelectorAll("a.tg-viewer-link[data-port]").forEach(a => { const u = new URL(a.getAttribute("href"), location.href); a.href = `http://${location.hostname}:${a.dataset.port}/${u.search}`; }); })();
    </script>
</div>
