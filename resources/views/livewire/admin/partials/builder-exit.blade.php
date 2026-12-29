{{-- When to exit? (Step 4, owner 21 Dec 2026: "I like it … build it"). The end of the trade's story, in the Step 3 style: the
     story (or the whole rule as JSON) on top, then 1 Close the trade when… (first one wins), 2 Each leg on its own (trades with legs), 3 While it's open, 4 Near
     expiry. Options rules count money on ₹ for the whole trade (default), % of premium or chart points. --}}
@php
    $SB = \App\Livewire\Admin\StrategyBuilder::class;
    $legs = $SB::tradeOf($ir) !== null;
    $fixed = \App\Domain\StrategyCompiler\Blocks\OptionCatalog::fixedLegs($ir['position'] ?? null);
    $name = ($u_ = \App\Domain\StrategyCompiler\Blocks\OptionCatalog::underlyingOfMarket($ir['market'] ?? null)) && isset($u_['future_prefix'])
        ? $u_['name'].' future' : strtoupper($ir['market'] ?? '');  // MCX: points of the front-month future
    $exitsList = $ir['position']['exits'] ?? [];
    $at = function (string $prefix) use ($exitsList) {
        foreach ($exitsList as $j => $x) {
            if (str_ends_with($prefix, '_') ? preg_match('/^'.$prefix.'(inr|pct_of_premium)$/', $x['kind']) : $x['kind'] === $prefix) {
                return $j;
            }
        }

        return null;
    };
    $blockAt = fn (string $b) => ($k = array_search($b, array_column($ir['exit'] ?? [], 'block'), true)) === false ? null : $k;
    $manageAt = fn (string $kind) => ($k = array_search($kind, array_map(fn ($b) => $b['params']['kind'] ?? null, $ir['manage'] ?? []), true)) === false ? null : $k;
    $stopPts = ($ir['stop']['params']['at'] ?? null) === 'points';
    $tgtPts = ($ir['target']['params']['kind'] ?? null) === 'points';
    $sides = array_unique(array_column($ir['ways'] ?? [], 'side'));
    $canFlip = in_array('long', $sides, true) && in_array('short', $sides, true);
    $oneLot = array_filter($ir['position']['legs'] ?? [], fn ($lg) => ($lg['lots'] ?? 1) < 2) !== [];
    $pct = $money === 'pct';
    $unit = fn () => $pct ? '%' : '₹';
    $story = $ending ?? ['close' => '', 'open' => [], 'expiry' => ''];
    $crypto = $SB::isCrypto($ir);
    $sw = fn (bool $on, string $row, string $label, bool $disabled = false) => '<button type="button" class="tg-st-sw" role="switch" aria-checked="'.($on ? 'true' : 'false').'"'
        .($disabled ? ' disabled' : ' wire:click="toggleExit(\''.$row.'\')"').' aria-label="'.e($label).'"></button>';
@endphp
<div class="tg-st" wire:key="stage-exit" x-data="{ view: 'story', copied: false }">
    <div>
        @if ($crypto)
            <p class="tg-st-step">Step 5 of 6 · Crypto · {{ $here['asset']['name'] ?? '' }}</p>
            <h1>When does the trade end?</h1>
        @else
            <p class="tg-st-step">Step {{ $legs ? '4 of 5' : '3 of 4' }} · {{ $here ? $here['asset']['name'] : $name }}{{ $legs ? ' '.\App\Livewire\Admin\StrategyBuilder::tradeWords($ir) : '' }}</p>
            <h1>When to exit?</h1>
        @endif
    </div>
    @if ($crypto)
        @include('livewire.admin.partials.builder-steps')
    @endif

    {{-- the whole trade as a story for everyone, the same rule as JSON for tech people --}}
    <section class="tg-st-box" aria-label="The trade's story">
        <div class="tg-st-boxhead">
            <div class="tg-bseg" role="group" aria-label="Show as">
                <button type="button" x-on:click="view = 'story'" :aria-pressed="view === 'story'">Story</button>
                <button type="button" x-on:click="view = 'json'" :aria-pressed="view === 'json'">JSON</button>
            </div>
            <button type="button" class="tg-bpick" x-show="view === 'json'" x-cloak
                x-on:click="navigator.clipboard?.writeText($refs.json.textContent); copied = true; setTimeout(() => copied = false, 1500)" x-text="copied ? 'Copied' : 'Copy'">Copy</button>
        </div>
        <p class="tg-st-story" x-show="view === 'story'" data-story>
            @if (($trigger['start'] ?? '') !== '')<b>Start</b> {{ \Illuminate\Support\Str::after($trigger['start'], 'Start ') }}@endif
            @foreach ($trigger['ways'] ?? [] as $wline)
                <b class="{{ str_starts_with($wline, 'Buy') ? 'up' : (str_starts_with($wline, 'Sell') ? 'dn' : '') }}">{{ \Illuminate\Support\Str::before($wline, ' if ') }} if</b> {{ \Illuminate\Support\Str::after($wline, ' if ') }}
            @endforeach
            @if ($story['close'] !== '')<b>Close</b> {{ \Illuminate\Support\Str::after($story['close'], 'Close ') }}@endif
            @foreach ($story['open'] as $o) {{ $o }}@endforeach
            @if ($story['expiry'] !== '') {{ $story['expiry'] }}@endif
        </p>
        <pre class="tg-st-json" x-show="view === 'json'" x-cloak x-ref="json" data-json>{{ $fullJson }}</pre>
    </section>

    @if ($legs)
        <div class="tg-st-line tg-st-money">
            <span>Count money on</span>
            <div class="tg-bseg" role="group" aria-label="Count money on">
                <button type="button" wire:click="setMoney('inr')" aria-pressed="{{ $money === 'inr' ? 'true' : 'false' }}">₹ whole trade</button>
                <button type="button" wire:click="setMoney('pct')" aria-pressed="{{ $money === 'pct' ? 'true' : 'false' }}">% of premium</button>
                <button type="button" wire:click="setMoney('pts')" aria-pressed="{{ $money === 'pts' ? 'true' : 'false' }}">{{ $name }} points</button>
            </div>
        </div>
    @endif

    @if (! empty($ir['source']['steps']['exit']))
        {{-- owner 29 Dec 2026: the program fills this screen from the video and says what it read, with the video's times --}}
        <section aria-label="From the video" class="space-y-1 rounded-2xl border border-emerald-200 bg-emerald-50/60 px-4 py-3">
            @foreach ($ir['source']['steps']['exit'] as $line)<p class="text-sm text-emerald-900">{{ $line }}</p>@endforeach
        </section>
    @endif

    {{-- Enter on another timeframe (mtf-entry-1, owner 29 Dec 2026: "signal in one time frame, entry exit on another … it might be any time frame") --}}
    @if (! $legs && ($ir['entry']['block'] ?? null) === 'order' && ! in_array($ir['setup'][0]['block'] ?? null, ['at_time'], true))
        @php
            $ordDef = app(\App\Domain\StrategyCompiler\Blocks\Vocabulary::class)->block('order');
            $waitOn = ($ir['entry']['params']['wait_tf'] ?? 'none') !== 'none';
            $sigTf = strtoupper((string) ($ir['tf'] ?? ''));
        @endphp
        <section class="tg-st-card" aria-labelledby="ex0">
            <h2 id="ex0">Enter the trade</h2>
            <p class="tg-st-help">The signal comes on {{ $sigTf }} candles. The entry can wait for a smaller timeframe to confirm first; its candle then sets the entry and a stop at the signal candle.</p>
            <div class="tg-st-row">
                <span class="t">Enter
                    @include('livewire.admin.partials.builder-pill', ['path' => 'ir.entry.params.wait_tf', 'spec' => $ordDef['params']['wait_tf'], 'only' => null])
                    @if ($waitOn)
                        when
                        @include('livewire.admin.partials.builder-pill', ['path' => 'ir.entry.params.confirm', 'spec' => $ordDef['params']['confirm'], 'only' => null])
                        within
                        @include('livewire.admin.partials.builder-pill', ['path' => 'ir.entry.params.within_min', 'spec' => $ordDef['params']['within_min'], 'only' => null])
                        minutes of the start; none in time = no trade
                    @endif
                </span>
            </div>
        </section>
    @endif

    {{-- 1 · Close the trade when… --}}
    <section class="tg-st-card" aria-labelledby="ex1">
        <h2 id="ex1"><span class="tg-st-n">1</span>Close the {{ $legs ? 'whole ' : '' }}trade when…</h2>
        <p class="tg-st-help">Whichever happens first closes everything.</p>
        @if ($legs)
            @if ($money === 'pts')
                @if ($fixed)
                    <div class="tg-st-row">{!! $sw($stopPts, 'against', 'Moves either way') !!}
                        <span class="t">{{ $name }} moves
                            @if ($stopPts)<label class="sr-only" for="ex-ag">Points</label><input id="ex-ag" type="number" min="1" class="tg-st-pill" wire:model.live.blur="ir.stop.params.points">@else 100 @endif
                            points either way</span></div>
                @else
                    <div class="tg-st-row">{!! $sw($tgtPts, 'profit', 'Moves your way') !!}
                        <span class="t">{{ $name }} moves
                            @if ($tgtPts)<label class="sr-only" for="ex-tp">Points your way</label><input id="ex-tp" type="number" min="1" class="tg-st-pill" wire:model.live.blur="ir.target.params.points">@else 100 @endif
                            points your way</span></div>
                    <div class="tg-st-row">{!! $sw($stopPts, 'loss', 'Moves against you') !!}
                        <span class="t">{{ $name }} moves
                            @if ($stopPts)<label class="sr-only" for="ex-sp">Points against</label><input id="ex-sp" type="number" min="1" class="tg-st-pill" wire:model.live.blur="ir.stop.params.points">@else 50 @endif
                            points against you</span></div>
                @endif
            @else
                @foreach (['profit' => 'Profit reaches', 'loss' => 'Loss reaches'] as $row => $label)
                    @php $j = $at($row.'_'); @endphp
                    <div class="tg-st-row">{!! $sw($j !== null, $row, $label) !!}
                        <span class="t">{{ $label }}
                            @if ($j !== null)
                                @unless ($pct)<span>₹</span>@endunless<label class="sr-only" for="ex-{{ $row }}">{{ $label }}</label><input id="ex-{{ $row }}" type="number" min="1" class="tg-st-pill wide" wire:key="exv-{{ $j }}-{{ $exitsList[$j]['kind'] }}" wire:model.live.blur="ir.position.exits.{{ $j }}.value">@if ($pct)<span>% of the premium</span>@endif
                            @else
                                {{ $pct ? ($row === 'profit' ? '50' : '25').'% of the premium' : '₹'.($row === 'profit' ? '3,000' : '2,000') }}
                            @endif
                        </span></div>
                    @if ($row === 'loss' && ($lim = $lx['limit']) !== null)
                        <div class="tg-lg-warn" role="note"><p><b>This can close every leg before {{ $lim['leg'] }} reaches its {{ $lim['stop'] }} stop.</b>
                            {{ $lim['above'] !== null ? 'That happens when the leg is '.($lim['side'] === 'buy' ? 'bought' : 'sold').' above ₹'.\App\Domain\StrategyCompiler\Blocks\IrRenderer::inr(ceil($lim['above'])).'.' : 'That stop alone loses more than this limit.' }}</p>
                            <button type="button" class="tg-bpick" wire:click="toggleExit('loss')">Switch this limit off</button>
                            <button type="button" class="tg-bpick" x-on:click="document.getElementById('ex-loss').select()">Raise it</button></div>
                    @endif
                @endforeach
                <div class="tg-st-row">{!! $sw($stopPts, 'against', 'Moves against you') !!}
                    <span class="t">{{ $name }} moves
                        @if ($stopPts)<label class="sr-only" for="ex-ag">Points</label><input id="ex-ag" type="number" min="1" class="tg-st-pill" wire:model.live.blur="ir.stop.params.points">@else {{ $fixed ? 100 : 50 }} @endif
                        points {{ $fixed ? 'either way' : 'against you' }}</span></div>
            @endif
        @else
            {{-- a chart rule: its stop is always on; the target can be switched off --}}
            @php $stopDef = $blocks['stop']; $need = \App\Domain\StrategyCompiler\Blocks\IrValidator::needed('stop', $ir['stop']['params'] ?? []); @endphp
            <div class="tg-st-row">{!! $sw(true, 'stop', 'Stop (always on)', true) !!}
                <span class="t">The stop is hit:
                    @include('livewire.admin.partials.builder-pill', ['path' => 'ir.stop.params.at', 'spec' => $stopDef['params']['at'] + (['level' => ['labels' => ['line' => 'the level']], 'structure' => ['labels' => ['line' => 'the broken high or low']], 'zone' => ['labels' => ['line' => 'the far edge of the zone']], 'candle_shape' => ['labels' => ['swing' => 'the far end of the candle shape']]][$ir['setup'][0]['block'] ?? ''] ?? []), 'only' => $SB::stopChoices($ir)])
                    @if ($need && $need !== 'level')@include('livewire.admin.partials.builder-pill', ['path' => 'ir.stop.params.'.$need, 'spec' => $stopDef['params'][$need], 'only' => null])@endif
                    @if ($need === 'level')@include('livewire.admin.partials.builder-pill', ['path' => 'ir.stop.params.level', 'spec' => $stopDef['params']['level'], 'only' => null])@endif
                    @if (in_array($ir['stop']['params']['at'] ?? null, $SB::PRICE_STOPS, true))
                        and @include('livewire.admin.partials.builder-pill', ['path' => 'ir.stop.params.offset_pts', 'spec' => $stopDef['params']['offset_pts'], 'only' => null]) points beyond it, at least
                        @include('livewire.admin.partials.builder-pill', ['path' => 'ir.stop.params.min_atr', 'spec' => ['unit' => 'Smallest stop distance in ATR'] + $stopDef['params']['min_atr'], 'only' => null]) ATR from the entry
                        <span class="sub">{{ empty($ir['stop']['params']['min_atr']) ? 'no smallest distance set: right after a break the stop can be so close that costs take most of the risk' : 'ATR = the usual size of one candle. A stop closer than this is moved out to it' }}</span>
                    @endif
                </span></div>
            @php $tOn = ($ir['target']['params']['kind'] ?? 'none') !== 'none'; $tDef = $blocks['target']; $tNeed = \App\Domain\StrategyCompiler\Blocks\IrValidator::needed('target', $ir['target']['params'] ?? []); @endphp
            <div class="tg-st-row">{!! $sw($tOn, 'target', 'Target') !!}
                <span class="t">The target is reached
                    @if ($tOn)
                        @include('livewire.admin.partials.builder-pill', ['path' => 'ir.target.params.kind', 'spec' => $tDef['params']['kind'], 'only' => $SB::targetChoices($ir)])
                        @if ($tNeed && $tNeed !== 'level')@include('livewire.admin.partials.builder-pill', ['path' => 'ir.target.params.'.$tNeed, 'spec' => $tDef['params'][$tNeed], 'only' => null])@endif
                        @if ($tNeed === 'level')@include('livewire.admin.partials.builder-pill', ['path' => 'ir.target.params.level', 'spec' => $tDef['params']['level'], 'only' => null])@endif
                    @else <span>: 2 R</span> @endif
                </span></div>
        @endif
        @php $k = $blockAt('time_exit'); @endphp
        <div class="tg-st-row">{!! $sw($k !== null, 'time', 'At a time') !!}
            <span class="t">At
                @if ($k !== null)<label class="sr-only" for="ex-time">Time</label><input id="ex-time" type="time" class="tg-st-pill" wire:model.live.blur="ir.exit.{{ $k }}.params.at">@else 15:15 @endif
                {{ ($ir['tz'] ?? '') === 'Asia/Kolkata' ? 'IST' : str_replace('_', ' ', \Illuminate\Support\Str::afterLast($ir['tz'] ?? '', '/')) }}</span></div>
        @include('livewire.admin.partials.builder-clock', ['field' => 'ex-time'])
        @php $k = $blockAt('time_in_trade'); @endphp
        <div class="tg-st-row">{!! $sw($k !== null, 'held', 'Open for a while') !!}
            <span class="t">It has been open for
                @if ($k !== null)
                    @php [$openN, $openUnit] = \App\Domain\StrategyCompiler\Blocks\OpenFor::split((int) ($ir['exit'][$k]['params']['minutes'] ?? 60)); @endphp
                    <span class="inline-flex flex-wrap items-center gap-2" x-data wire:key="held-{{ $openN }}-{{ $openUnit }}">
                        <label class="sr-only" for="ex-held">How many</label><input id="ex-held" x-ref="n" type="number" min="1" max="999" value="{{ $openN }}" class="tg-st-pill" x-on:change="$wire.openFor($refs.n.value, $refs.u.value)">
                        <label class="sr-only" for="ex-held-unit">Minutes, hours, days, weeks or months</label>
                        <select id="ex-held-unit" x-ref="u" class="tg-st-pill" x-on:change="$wire.openFor($refs.n.value, $refs.u.value)">@foreach (array_reverse(array_keys(\App\Domain\StrategyCompiler\Blocks\OpenFor::UNITS)) as $u)<option value="{{ $u }}" @selected($u === $openUnit)>{{ $openN === 1 ? $u : $u.'s' }}</option>@endforeach</select>
                    </span>
                @else 1 hour @endif
                <span class="sub">{{ $k !== null && \App\Domain\StrategyCompiler\Blocks\OpenFor::closesByClock($ir) ? '"At a time" above is also on: whichever comes first closes the trade' : 'counted from the entry, nights and weekends included' }}</span></span></div>
        @if (\App\Domain\StrategyCompiler\Blocks\OpenFor::capped($ir))
            <p class="tg-st-help" role="note">No time limit is set, so a trade closes after 3 days at the latest. For a longer trade switch on "Open for a while" and choose days, weeks or months.</p>
        @endif
        @php $k = $blockAt('candle_exit'); $ceDef = $blocks['candle_exit']; @endphp
        <div class="tg-st-row">{!! $sw($k !== null, 'candle', 'A candle closes against the trade') !!}
            <span class="t">A
                @if ($k !== null)
                    @include('livewire.admin.partials.builder-pill', ['path' => "ir.exit.$k.params.tf", 'spec' => $ceDef['params']['tf'], 'only' => null])
                    candle closes against the trade past
                    @include('livewire.admin.partials.builder-pill', ['path' => "ir.exit.$k.params.line", 'spec' => $ceDef['params']['line'], 'only' => null])
                    @if (($ir['exit'][$k]['params']['line'] ?? 'ema') === 'ema')
                        @include('livewire.admin.partials.builder-pill', ['path' => "ir.exit.$k.params.period", 'spec' => $ceDef['params']['period'], 'only' => null])
                    @endif
                @else {{ strtoupper($ir['tf'] ?? '15m') }} candle closes against the trade past the EMA 20 @endif
                <span class="sub">any timeframe, smaller or larger than the signal's; out at the next minute's open</span></span></div>
        @php $k = $blockAt('signal_flip'); @endphp
        <div class="tg-st-row">{!! $sw($k !== null, 'flip', 'The signal flips', ! $canFlip && $k === null) !!}
            <span class="t">The signal flips<span class="sub">{{ $canFlip ? 'a box of the other side (Which way?) turns true' : 'optional: you can leave this off. It needs a Buy if and a Sell if box in step '.($legs ? '3' : '2') }}</span></span></div>
    </section>

    @if ($legs)
        @include('livewire.admin.partials.builder-legs-exit')
    @endif

    {{-- 2 · While it's open (3 for a trade with legs) --}}
    <section class="tg-st-card" aria-labelledby="ex2">
        <h2 id="ex2"><span class="tg-st-n">{{ $legs ? 3 : 2 }}</span>While {{ $legs ? 'the whole trade is' : "it's" }} open</h2>
        @if ($legs)
            @php $j = $at('lock_'); $lx = $j === null ? null : $exitsList[$j]; $lp = $lx && str_ends_with($lx['kind'], 'pct_of_premium'); @endphp
            <div class="tg-st-row">{!! $sw($j !== null, 'lock', 'Lock in profit') !!}
                <span class="t">Lock in profit: once
                    @if ($j !== null)
                        @unless ($lp)<span>₹</span>@endunless<label class="sr-only" for="ex-lock">Profit reached</label><input id="ex-lock" type="number" min="1" class="tg-st-pill wide" wire:key="exv-{{ $j }}-{{ $exitsList[$j]['kind'] }}" wire:model.live.blur="ir.position.exits.{{ $j }}.value">@if ($lp)<span>%</span>@endif
                        is reached, never fall below
                        @unless ($lp)<span>₹</span>@endunless<label class="sr-only" for="ex-keep">Never below</label><input id="ex-keep" type="number" min="0" class="tg-st-pill wide" wire:key="exk-{{ $j }}-{{ $exitsList[$j]['kind'] }}" wire:model.live.blur="ir.position.exits.{{ $j }}.keep">@if ($lp)<span>%</span>@endif
                    @else
                        {{ $pct ? '40% is reached, never fall below 10%' : '₹1,500 is reached, never fall below ₹500' }}
                    @endif
                </span></div>
            @php $j = $at('half_'); $hp = $j !== null && str_ends_with($exitsList[$j]['kind'], 'pct_of_premium'); @endphp
            <div class="tg-st-row">{!! $sw($j !== null, 'half', 'Take half off', $oneLot && $j === null) !!}
                <span class="t">Take half off at
                    @if ($j !== null)
                        @unless ($hp)<span>₹</span>@endunless<label class="sr-only" for="ex-half">Profit</label><input id="ex-half" type="number" min="1" class="tg-st-pill wide" wire:key="exv-{{ $j }}-{{ $exitsList[$j]['kind'] }}" wire:model.live.blur="ir.position.exits.{{ $j }}.value">@if ($hp)<span>% of the premium</span>@endif
                    @else {{ $pct ? '30% of the premium' : '₹1,500' }} @endif
                    {{ ($j !== null ? ! $hp : ! $pct) ? 'profit' : '' }}
                    @if ($oneLot)<span class="sub">needs 2 or more lots on every leg (step 2)</span>@endif</span></div>
        @else
            @php $mDef = $blocks['manage']; @endphp
            @foreach (['breakeven' => ['Move the stop to entry at', 'at_r', 'R'], 'half_off' => ['Take half off at', 'at_r', 'R'], 'trail_atr' => ['Trail the stop', 'atr_mult', 'ATR behind'], 'trail_swing' => ['Trail the stop behind each', 'tf', 'swing']] as $kind => [$label, $param, $after])
                @php $k = $manageAt($kind); @endphp
                <div class="tg-st-row">{!! $sw($k !== null, $kind, $label) !!}
                    <span class="t">{{ $label }}
                        @if ($k !== null)
                            @include('livewire.admin.partials.builder-pill', ['path' => "ir.manage.$k.params.$param", 'spec' => $mDef['params'][$param], 'only' => null])
                        @else {{ ['at_r' => '1', 'atr_mult' => '2', 'tf' => strtoupper($ir['tf'] ?? '15m')][$param] }} @endif
                        {{ $after }}
                        @if ($kind === 'trail_atr' && $k !== null)
                            on {{-- mtf-exit-1: the trail's own candles --}}
                            @include('livewire.admin.partials.builder-pill', ['path' => "ir.manage.$k.params.tf", 'spec' => $mDef['params']['tf'], 'only' => null])
                            candles
                        @endif</span></div>
            @endforeach
        @endif
    </section>

    {{-- 3 · Near expiry (options only) --}}
    @if ($legs)
        <section class="tg-st-card" aria-labelledby="ex3">
            <h2 id="ex3"><span class="tg-st-n">4</span>Near expiry</h2>
            @php $j = $at('before_expiry_days'); @endphp
            <div class="tg-st-row">{!! $sw($j !== null, 'expiry', 'Close before expiry') !!}
                <span class="t">Close
                    @if ($j !== null)<label class="sr-only" for="ex-days">Days</label><input id="ex-days" type="number" min="1" max="30" class="tg-st-pill" wire:key="exv-{{ $j }}-{{ $exitsList[$j]['kind'] }}" wire:model.live.blur="ir.position.exits.{{ $j }}.value">@else 1 @endif
                    {{ ($j !== null ? (int) $exitsList[$j]['value'] : 1) === 1 ? 'day' : 'days' }} before expiry<span class="sub">off: the trade can be held to expiry and settles at its last price</span></span></div>
        </section>
    @endif

    @if ($crypto)
        {{-- crypto (owner 23 Dec 2026, mockup 122 v2): funding, and the day's brakes moved here from Start --}}
        <section class="tg-st-card" aria-labelledby="ex4">
            <h2 id="ex4">Funding</h2>
            <p class="tg-st-help">CoinDCX charges or pays funding on an open perpetual a few times a day. Rates are collected from 23 Dec 2026.</p>
            <div class="tg-st-row">
                <button type="button" class="tg-st-sw" role="switch" aria-checked="false" disabled aria-label="Close before funding is charged (being built)"></button>
                <span class="t">Close before funding is charged<span class="tg-st-soonchip">being built</span><span class="sub">Out a few minutes before each funding time, only when you would pay it</span></span>
            </div>
        </section>
        @include('livewire.admin.partials.builder-guard', ['title' => 'Stop for the day when', 'numbered' => false])
    @endif

    <div class="tg-st-bar">
        <div>
            @if ($crypto)
                <button type="button" class="tg-st-btn" wire:click="toSize">← How much</button>
                <button type="button" class="tg-st-btn main" wire:click="toReview">Next: check it →</button>
            @else
                <button type="button" class="tg-st-btn" wire:click="toStart">← Start</button>
                <button type="button" class="tg-st-btn main" wire:click="toReview">Next: your trade, start to end&nbsp;→</button>
            @endif
        </div>
    </div>
</div>
