{{-- Your trade, start to end (Step 5, owner 21 Dec 2026: "complete story of trade, highlight the missing point, on click take
     the user to that step; save and backtest, historical story view, paper, live as in Sentinel"). The story in 4 parts with
     red missing points, then ① Save ② Backtest ③ Paper ④ Live (locked behind its gate). Trade numbers on top for option legs. --}}
@php
    $SB = \App\Livewire\Admin\StrategyBuilder::class;
    $legs = $SB::tradeOf($ir) !== null;
    $name = strtoupper($ir['market'] ?? '');
    $R = \App\Domain\StrategyCompiler\Blocks\IrRenderer::class;
    $miss = collect($redPoints)->groupBy('step');
    $story = $ending ?? ['close' => '', 'open' => [], 'expiry' => ''];
    $trade = $legs ? \App\Domain\StrategyCompiler\Blocks\OptionCatalog::words($ir['position'] ?? null)
        : 'The '.$name.' chart itself, '.strtoupper($ir['tf'] ?? '').' candles.';
    $rv = $review ?? [];
    $run = $rv['run'] ?? null;
    $kpi = $rv['kpi'] ?? null;
    $examHidden = $rv['examHidden'] ?? null;  // split-guard-1
    $onPaper = ($rv['stage'] ?? null) === \App\Domain\Strategy\Enums\StrategyStage::Paper;
    $now = match (true) { $onPaper => 3, (bool) ($rv['done'] ?? false) => 2, $run !== null => 2, default => 1 };
    $ready = $redPoints === [];
    $money = fn ($v, $unit) => $unit === 'inr' ? ($v < 0 ? '−' : '+').'₹'.$R::inr(abs(round($v))) : ($v < 0 ? '−' : '+').number_format(abs($v), 1).' R';
    $goto = ['trade' => 'Step 2', 'start' => 'Step '.($legs ? 3 : 2), 'exit' => 'Step '.($legs ? 4 : 3), 'name' => 'the name below'];
    $part = function (string $step) use ($miss, $goto) {
        return $miss->get($step, collect())->all();
    };
    $crypto = $SB::isCrypto($ir);  // crypto: Step 6 "Check" (owner 23 Dec 2026, mockup 122 v2), its money numbers and the ladder
    $numbers = $rv['numbers'] ?? null;
    if ($crypto) {
        $goto = ['start' => 'Step 2 · Start', 'way' => 'Step 3 · Which way', 'size' => 'Step 4 · How much', 'exit' => 'Step 5 · Exit', 'name' => 'the name below'];
    }
    $busy = $run && in_array($run->status, [\App\Domain\Strategy\Enums\TestRunStatus::Queued, \App\Domain\Strategy\Enums\TestRunStatus::Running], true);
@endphp
<div class="tg-st" wire:key="stage-review" x-data="{ view: 'story', copied: false }" @if ($busy) wire:poll.3s @endif>
    <div>
        @if ($crypto)
            <p class="tg-st-step">Step 6 of 6 · Crypto · {{ $here['asset']['name'] ?? '' }}</p>
            <h1>{{ $kpi ? 'Your backtest result' : ($busy ? 'Testing your rule' : 'Check it, then test it') }}</h1>
        @else
            <p class="tg-st-step">Step {{ $legs ? '5 of 5' : '4 of 4' }} · {{ $here ? $here['asset']['name'] : $name }}{{ $legs ? ' '.\App\Livewire\Admin\StrategyBuilder::tradeWords($ir) : '' }}</p>
            <h1>Your trade, start to end</h1>
        @endif
    </div>
    @if ($crypto)
        @include('livewire.admin.partials.builder-steps')
    @endif

    @if ($legs)
        <livewire:admin.builder-payoff :ir="$ir" :compact="true" :key="'payoff-review'" />
    @endif

    @php
        // owner 29 Dec 2026: the last screen sums up what came from the video, what is our choice and what no piece holds yet
        $read = collect($ir['source']['steps'] ?? [])->flatten()->filter(fn ($l) => is_string($l));
        $ours = $read->filter(fn ($l) => str_contains($l, 'our choice'))->values();
        $cannotYet = isset($draft) && $draft ? collect($draft->not_fitting ?? []) : collect();
    @endphp
    @if ($read->isNotEmpty() || $cannotYet->isNotEmpty())
        <section class="tg-st-card" aria-labelledby="rv-video-h">
            <h2 id="rv-video-h">From the video</h2>
            <p class="tg-st-help">{{ $read->count() - $ours->count() }} parts read from the video · {{ $ours->count() }} our choice · {{ $cannotYet->count() }} not possible yet</p>
            @foreach ($ours as $l)<p class="text-sm text-amber-800">Our choice: {{ $l }}</p>@endforeach
            @foreach ($cannotYet as $l)<p class="text-sm text-rose-700">Can't do yet: {{ $l }}</p>@endforeach
        </section>
    @endif

    {{-- the story in 4 parts; red = missing, tap it to go to that step --}}
    <section class="tg-st-card tg-rv-story" aria-labelledby="rv-h">
        <h2 id="rv-h">The story</h2>
        <p class="tg-st-help">{{ $ready ? 'Every part is ready.' : 'Red = missing. Tap it to go to that step.' }}</p>
        @foreach (array_filter(['trade' => $legs ? 'What you trade' : null, 'start' => 'When it starts', 'way' => $crypto ? 'Which way' : null, 'size' => $crypto ? 'How much' : null, 'exit' => 'When it ends']) as $step => $title)
            <div class="tg-rv-part">
                <h3><span class="tg-st-n">{{ $loop->iteration }}</span>{{ $title }}
                    <button type="button" class="tg-rv-edit" wire:click="goStep('{{ $step }}')">Change</button></h3>
                <p>
                    @if ($step === 'trade'){{ $trade }}
                    @elseif ($step === 'size')
                        @php $mw = \App\Domain\StrategyCompiler\Blocks\PerpRules::wallet($ir['money']['wallet'] ?? null); @endphp
                        @if ($mw){{ $mw['name'] }}, {{ ($ir['money']['size']['mode'] ?? '') === 'pct' ? $ir['money']['size']['value'].'% of the wallet' : $mw['symbol'].number_format((float) $ir['money']['size']['value']) }} at risk a trade, {{ $ir['money']['leverage'] }}× leverage, the test starts with {{ $mw['symbol'].number_format((float) $ir['money']['test_wallet']) }}.@endif
                    @elseif ($step === 'start' && $crypto)
                        {{ $trigger['start'] ?? '' }} {{ $trigger['guard'] ?? '' }}
                    @elseif ($step === 'way')
                        @php $wi = $SB::wayOf($ir); @endphp
                        {{ ['signal' => 'With the signal: buy on an up signal, sell on a down one.', 'long' => 'Buy only.', 'short' => 'Sell only.', 'own' => '', 'none' => ''][$wi] }}
                        @foreach ($trigger['ways'] ?? [] as $w) {{ $w }}@endforeach
                        {{ $trigger['neither'] ?? '' }}
                    @elseif ($step === 'start')
                        {{ $trigger['start'] ?? '' }}
                        @foreach ($trigger['ways'] ?? [] as $w) {{ $w }}@endforeach
                        {{ $trigger['neither'] ?? '' }} {{ $trigger['guard'] ?? '' }}
                    @else
                        {{ $story['close'] }} @foreach ($story['open'] as $o) {{ $o }}@endforeach {{ $story['expiry'] }}
                    @endif
                    @if ($part($step) === [])<span class="ok" aria-label="ready">✓</span>@endif
                </p>
                @foreach ($part($step) as $m)
                    <button type="button" class="tg-rv-miss" wire:click="goStep('{{ $step }}', '{{ $m['focus'] ?? '' }}')">{{ $m['text'] }} <span>→ {{ $goto[$step] }}</span></button>
                @endforeach
            </div>
        @endforeach
        <div class="tg-rv-part" x-data>
            <h3><span class="tg-st-n">{{ $crypto ? 5 : ($legs ? 4 : 3) }}</span>Name</h3>
            <div class="tg-st-line tg-rv-name">
                <label class="sr-only" for="rv-name">Name</label>
                <input id="rv-name" x-ref="name" type="text" maxlength="80" class="tg-st-pill" wire:model.live.blur="ir.name" placeholder="e.g. NIFTY 09:20 straddle">
            </div>
            @foreach ($part('name') as $m)
                <button type="button" class="tg-rv-miss" x-on:click="$refs.name.focus()">{{ $m['text'] }}</button>
            @endforeach
        </div>
    </section>

    @if ($crypto && $numbers)
        @include('livewire.admin.partials.builder-numbers')
        @if ($rv['same'] ?? null)
            @include('livewire.admin.partials.builder-same', ['same' => $rv['same']])
        @endif
    @endif

    {{-- ① Save ② Backtest ③ Paper ④ Live --}}
    <section class="tg-st-card tg-rv-card" aria-labelledby="rv-s">
        <h2 id="rv-s" class="sr-only">Stages</h2>
        <ol class="tg-rail4">
            @foreach ([1 => 'Save', 2 => 'Backtest', 3 => 'Paper', 4 => 'Live 🔒'] as $n => $t)
                <li class="{{ $n === $now ? 'cur' : '' }} {{ $n < $now ? 'done' : '' }}" @if ($n === $now) aria-current="step" @endif>{{ $t }}</li>
            @endforeach
        </ol>
        @error('review')<p class="tg-rv-err" role="alert">{{ $message }}</p>@enderror

        @if (! ($rv['saved'] ?? false) || ! $run)
            <button type="button" class="tg-st-btn main tg-rv-main" wire:click="saveAndTest" wire:loading.attr="disabled" wire:target="saveAndTest" @disabled(! $ready)><span wire:loading.remove wire:target="saveAndTest">Save and backtest</span><span wire:loading wire:target="saveAndTest">Saving…</span></button>
            <p class="tg-st-help">{{ $ready ? 'Saves this rule, then tests it once on all our data (the official test). It starts as soon as the T40 is free.' : 'Fix the red points first; the button stays grey until then.' }}</p>
        @elseif ($busy || (($rv['waited'] ?? false) && $kpi && $kpi['trades'] > 0))
            <x-tg.test-wait :run="$run" :market="$here['asset']['name'] ?? $name" :name="$ir['name'] ?? ''" wire:key="wait-{{ $run->id }}" />
        @elseif ($run->status === \App\Domain\Strategy\Enums\TestRunStatus::Failed)
            <p class="tg-rv-err" role="alert">The backtest failed: {{ \Illuminate\Support\Str::limit((string) $run->error, 200) }}</p>
            <button type="button" class="tg-st-btn main tg-rv-main" wire:click="saveAndTest" wire:loading.attr="disabled" wire:target="saveAndTest"><span wire:loading.remove wire:target="saveAndTest">Test again</span><span wire:loading wire:target="saveAndTest">Queuing…</span></button>
        @endif

        @if ($rv['outdated'] ?? false)
            <p class="tg-rv-wait" role="status">The test engine was fixed after this test. The rule is the same, so it can be tested once more on the fixed engine.</p>
            <button type="button" class="tg-st-btn main tg-rv-main" wire:click="saveAndTest" wire:loading.attr="disabled" wire:target="saveAndTest"><span wire:loading.remove wire:target="saveAndTest">Test again on the fixed engine</span><span wire:loading wire:target="saveAndTest">Queuing…</span></button>
        @endif

        @if ($rv['why_none'] ?? null)
            <p class="tg-rv-wait" role="status"><b>Why no trades:</b> {{ $rv['why_none'] }}</p>
        @endif
        @foreach ($rv['short'] ?? [] as $line)
            @if ($line['calm'])
                <p class="tg-st-help">{{ $line['text'] }}</p>
            @else
                <p class="tg-rv-wait" role="status"><b>Not enough history:</b> {{ $line['text'] }}</p>
            @endif
        @endforeach

        @if ($kpi)
            <h3 class="tg-rv-sub">After the backtest</h3>
            @if ($numbers)
                <p class="tg-st-help">The full result is below: money, every number, the bad days and real-or-luck checks.</p>
            @else
            <x-tg.exam-hidden :hidden="$examHidden" :after="$examAfter ?? null" class="mb-2" />
            <x-tg.real-costs :result="$run?->result ?? []" class="mb-2" />
            <dl class="tg-pay-stats">
                <div><dt>Trades</dt><dd>{{ $kpi['trades'] }}</dd></div>
                <div><dt>Won</dt><dd>{{ $kpi['won'] === null ? '—' : $kpi['won'].'%' }}</dd></div>
                <div><dt>{{ $kpi['unit'] === 'inr' ? 'After charges' : 'Net, after costs' }}</dt><dd class="{{ $kpi['money'] >= 0 ? 'up' : 'dn' }}">{{ $money($kpi['money'], $kpi['unit']) }}</dd></div>
                <div><dt>Worst dip</dt><dd class="dn">{{ $kpi['dip'] == 0 ? '0' : $money($kpi['dip'], $kpi['unit']) }}</dd></div>
            </dl>
            @endif
            @if ($rv['trades'] !== [])
                @include('livewire.admin.partials.builder-trades', ['trades' => $rv['trades'], 'money' => $money, 'keyp' => 'rvt'])
                <p class="tg-st-help">Newest first{{ count($rv['trades']) > 30 ? ', 30 of '.count($rv['trades']) : '' }}. Each trade opens its Story on the chart.</p>
                @php
                    $gaps = collect($rv['trades'])->pluck('gap')->filter()->sort()->values();
                    $step = $gaps->isEmpty() ? null : $gaps[intdiv($gaps->count(), 2)];
                @endphp
                @if ($legs)
                    <p class="tg-st-help">Amounts are after charges. Profit and loss limits are checked on the stored option prices{{ $step ? ' (about every '.$step.' min here)' : '' }}; the trade closes at the next stored price, so a fast move can end it past its limit.</p>
                @endif
            @endif
            @if ($onPaper)
                @php $pp = $rv['paper']['summary'] ?? null; @endphp
                <p class="tg-rv-wait" role="status">On paper{{ $pp ? ': '.($pp['trades'] ?? 0).' trades so far' : ' from the next candle' }}@if ($pp && isset($pp['net_inr']) && ($pp['trades'] ?? 0) > 0), {{ $money($pp['net_inr'], 'inr') }} after charges @endif. Telegram sends a card for every setup.</p>
                <button type="button" class="tg-st-btn" wire:click="paperStage(false)">Pause paper trading</button>
                <p class="tg-st-help">Paused, it starts no new trade; one that is still open is followed to its own end.</p>
            @else
                <button type="button" class="tg-st-btn main tg-rv-main" wire:click="paperStage(true)">Send to paper trading</button>
                <p class="tg-st-help">{{ $legs ? 'Sentinel opens the legs on the live option chain at every start, prices them like the backtest (bid / ask, your exits, charges) and sends the Telegram cards. Paper only: no real order.' : 'Sentinel takes every setup on paper with live prices and sends the Telegram cards, like the strategies running today.' }}</p>
            @endif
        @endif
    </section>

    @if (! $crypto && ($rv['same'] ?? null))
        @include('livewire.admin.partials.builder-same', ['same' => $rv['same']])
    @endif

    {{-- ④ Live: locked behind THE gate, config/strategy_stages.json (owner 23 Dec: one place for every market) --}}
    @if ($crypto)
        {{-- crypto: the ladder (doc 101) Paper → Manual → Dry run → One-click → Auto, each after the one before --}}
        <section class="tg-st-card tg-rv-lock" aria-labelledby="rv-l">
            <h2 id="rv-l">From paper to automatic</h2>
            <p class="tg-st-help">{{ $kpi ? 'Paper opens after the backtest. ' : 'Locked until the backtest is done. ' }}Each next step unlocks after the one before.</p>
            <ul class="tg-st-grid">
                <li class="{{ $onPaper ? 'done' : '' }}"><b>① Paper</b>{{ $onPaper ? 'running' : ($kpi ? 'open now' : '🔒') }}</li>
                <li><b>② Manual</b>🔒 ▶ Place + PIN</li>
                <li><b>③ Dry run</b>🔒 decides, sends nothing</li>
                <li><b>④ One-click</b>🔒 after the gate</li>
                <li><b>⑤ Auto</b>🔒 your yes</li>
            </ul>
            <p class="tg-st-help">Gate: {{ implode(', ', \App\Domain\Strategy\Support\LiveGate::lines()) }}. Manual, dry run and One-click for builder rules<span class="tg-st-soonchip">being built</span></p>
        </section>
    @else
    <section class="tg-st-card tg-rv-lock" aria-labelledby="rv-l">
        <h2 id="rv-l">🔒 Live unlocks when</h2>
        <ul>
            @foreach (\App\Domain\Strategy\Support\LiveGate::lines() as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
        <p class="tg-st-help">Then switch it to One-click on the <a href="{{ route('auto-trade', ['tab' => 'strategies']) }}">Auto trade page</a> (you tap ▶ Place and give your PIN), Auto later. The same rule for every market and strategy.</p>
    </section>
    @endif

    <div class="tg-st-bar">
        <div>
            <button type="button" class="tg-st-btn" wire:click="toExits">← {{ $crypto ? 'Exit' : 'When to exit' }}</button>
            <button type="button" class="tg-st-btn" wire:click="toCheck">The full rule page</button>
        </div>
    </div>
</div>
