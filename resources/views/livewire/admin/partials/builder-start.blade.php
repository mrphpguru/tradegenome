{{-- When should the trade start? (mockup 120, owner 21 Dec 2026: "every trade is a story"). One sentence screen: Start · Only if
     (All / Any) · Don't trade when, with the story (or the same rule as JSON) on top. Pieces come from the vocabulary (SC-1 R19). --}}
@php
    $SB = \App\Livewire\Admin\StrategyBuilder::class;
    $startIs = $SB::startOf($ir);
    $legs = $SB::tradeOf($ir) !== null;
    $hasOptions = (bool) $optionsUnderlying;
    $ways = $ir['ways'] ?? [];
    $fixed = \App\Domain\StrategyCompiler\Blocks\OptionCatalog::fixedLegs($ir['position'] ?? null);
    $sided = array_filter($ways, fn ($w) => $w['side'] !== 'any') !== [];
    $limits = $ir['day_limits'] ?? [];
    $dayPreset = match (true) {
        ($ir['days'] ?? []) === ['mon', 'tue', 'wed', 'thu', 'fri'] => 'weekdays',
        count($ir['days'] ?? []) === 7 => 'all',
        count($ir['days'] ?? []) === 1 => $ir['days'][0],
        default => 'custom',
    };
    $groups = [
        'indicator' => ['Indicator', 'RSI, EMA, ATR, MACD, Supertrend, ADX, Bollinger, SMA', ['rsi_level', 'rsi_band', 'price_vs_ema', 'atr_level', 'macd_level', 'supertrend_side', 'adx_level', 'bands_side', 'price_vs_sma'], ['Ichimoku', 'Pivots / CPR']],
        'price' => ['Price', 'Above / below a level such as the previous day high; at a zone or channel line; a range not too small or too wide; room to the next level', ['price_vs_level', 'zone_side', 'range_size', 'room_to_level'], ['Round numbers', "Today's open"]],
        'candle' => ['Candle', 'Engulfing, rejection, strong, inside then a break; green / red; big enough', ['candle_side', 'candle_colour', 'candle_size'], []],
        'volume' => ['Volume', "Traded volume against its average, price against the day's VWAP", ['volume_level', 'price_vs_vwap'], []],  // volume-1, 29 Dec 2026
        'options' => ['Options & VIX', 'India VIX, ATM IV, PCR, OI', [], ['India VIX', 'ATM IV', 'PCR', 'OI']],
        'day' => ['Day', 'Between times'.($hasOptions ? ', expiry day' : ''), array_values(array_filter(['time_between', $hasOptions ? 'expiry_day' : null])), ['Monday only', 'Gap up / down']],
        'trend' => ['Trend', "Up or down by highs and lows, trend line direction, fast EMA over slow EMA, Sentinel's bias, the last session's move", ['structure_side', 'trend_line_side', 'ema_pair', 'bias_side', 'session_move'], []],
    ];
    $sideTag = ['long' => '▲ Buy if', 'short' => '▼ Sell if', 'any' => 'Trade if'];
    $story = $trigger ?? ['start' => '', 'ways' => [], 'neither' => '', 'guard' => ''];
    $crypto = $SB::isCrypto($ir);  // crypto: Start and Which way are two steps (owner 23 Dec 2026, mockup 122 v2)
    $onWay = $crypto && $stage === 'way';
    if ($crypto) {
        unset($groups['options']);  // India VIX, option IV / PCR / OI: an NSE and MCX idea, not crypto's
        $groups['indicator'][2][] = 'price_between_emas';  // several EMAs (owner 23 Dec 2026)
    }
    $wayIs = $SB::wayOf($ir);
    $canSignal = collect($ir['setup'] ?? [])->contains(fn ($st) => in_array('direction', $blocks[$st['block']]['outputs'] ?? [], true));
    $pickNums = collect($groups)->flatMap(fn ($g) => $g[2])->unique()->mapWithKeys(fn ($b) => [$b => $SB::pickNumbers($blocks[$b])])->all();
@endphp
<div class="tg-st" wire:key="stage-{{ $stage }}" x-data="{ view: 'story', box: 0, kind: null, item: null, side: false, copied: false, nums: @js($pickNums), vals: {} }">
    <div>
        @if ($crypto)
            <p class="tg-st-step">Step {{ $onWay ? 3 : 2 }} of 6 · Crypto · {{ $here['asset']['name'] ?? '' }}</p>
            <h1>{{ $onWay ? 'Buy, sell, or both?' : 'When should the trade start?' }}</h1>
        @else
            <p class="tg-st-step">Step {{ $legs ? '3 of 5' : '2 of 4' }} · {{ $here ? $here['asset']['name'] : strtoupper($ir['market'] ?? '') }}{{ $legs ? ' '.\App\Livewire\Admin\StrategyBuilder::tradeWords($ir) : '' }}</p>
            <h1>When should the trade start?</h1>
        @endif
    </div>
    @if ($crypto)
        @include('livewire.admin.partials.builder-steps')
    @endif

    @php
        $readStart = $ir['source']['steps'][$onWay ? 'way' : 'start'] ?? [];  // what the program read from the video for this screen (28–29 Dec 2026)
        $cannot = ! $onWay && isset($draft) && $draft ? ($draft->not_fitting ?? []) : [];
    @endphp
    @if ($readStart !== [] || $cannot !== [])
        {{-- owner 28 Dec 2026: the program fills this screen from the video and says what it read, and what no choice can hold yet --}}
        <section aria-label="From the video" class="space-y-1 rounded-2xl border border-emerald-200 bg-emerald-50/60 px-4 py-3">
            @foreach ($readStart as $line)<p class="text-sm text-emerald-900">{{ $line }}</p>@endforeach
            @foreach ($cannot as $line)<p class="text-sm text-amber-800">Can't do yet: {{ $line }}</p>@endforeach
            <p class="text-xs text-emerald-800">Change any choice below if the video means something else.</p>
        </section>
    @endif

    {{-- the rule so far: a story for everyone, the same rule as JSON for tech people --}}
    <section class="tg-st-box" aria-label="The rule so far">
        <div class="tg-st-boxhead">
            <div class="tg-bseg" role="group" aria-label="Show as">
                <button type="button" x-on:click="view = 'story'" :aria-pressed="view === 'story'">Story</button>
                <button type="button" x-on:click="view = 'json'" :aria-pressed="view === 'json'">JSON</button>
            </div>
            <button type="button" class="tg-bpick" x-show="view === 'json'" x-cloak
                x-on:click="navigator.clipboard?.writeText($refs.json.textContent); copied = true; setTimeout(() => copied = false, 1500)" x-text="copied ? 'Copied' : 'Copy'">Copy</button>
        </div>
        <p class="tg-st-story" x-show="view === 'story'" data-story>
            @if ($story['start'] !== '')<b>Start</b> {{ \Illuminate\Support\Str::after($story['start'], 'Start ') }}@endif
            @foreach ($story['ways'] as $wline)
                <b class="{{ str_starts_with($wline, 'Buy') ? 'up' : (str_starts_with($wline, 'Sell') ? 'dn' : '') }}">{{ \Illuminate\Support\Str::before($wline, ' if ') }} if</b> {{ \Illuminate\Support\Str::after($wline, ' if ') }}
            @endforeach
            @if ($story['neither'] !== '') {{ $story['neither'] }}@endif
            <b>On</b> {{ \Illuminate\Support\Str::after($story['guard'], 'On ') }}
        </p>
        <pre class="tg-st-json" x-show="view === 'json'" x-cloak x-ref="json" data-json>{{ $ruleJson }}</pre>
    </section>

    {{-- 1 · Start: the one thing that fires the trade --}}
    @unless ($onWay)
    <section class="tg-st-card" aria-labelledby="st1">
        <h2 id="st1"><span class="tg-st-n">1</span>Start</h2>
        <p class="tg-st-help">{{ $crypto ? 'What makes the trade start? Pick one.' : 'The moment we look.' }}</p>
        <div class="tg-st-tiles" role="group" aria-label="Start with">
            <button type="button" class="tg-st-tile" aria-pressed="{{ $startIs === 'time' ? 'true' : 'false' }}" wire:click="startKind('time')"
                @if ($startIs === 'custom') wire:confirm="Your steps are replaced by one start at a time. Go on?" @endif><b>At a time or session</b>@if ($crypto)A clock time, or a session by its name @else{{ ($ir['tz'] ?? '') === 'Asia/Kolkata' ? \App\Livewire\Admin\StrategyBuilder::firstClock($ir['market'] ?? null) : '08:00' }}, every chosen day, or after the opening hour @endif</button>
            <button type="button" class="tg-st-tile" aria-pressed="{{ $startIs === 'indicator' ? 'true' : 'false' }}" wire:click="startKind('indicator')"
                @if ($startIs === 'custom') wire:confirm="Your steps are replaced by one indicator start. Go on?" @endif><b>Indicator</b>{{ $crypto ? 'Price meets a line (EMA, RSI), or MACD, Supertrend, Bollinger bands' : 'EMA, RSI, MACD, Supertrend, Bollinger' }}</button>
            <button type="button" class="tg-st-tile" aria-pressed="{{ $startIs === 'price' ? 'true' : 'false' }}" wire:click="startKind('price')"
                @if ($startIs === 'custom') wire:confirm="Your steps are replaced by one price action start. Go on?" @endif><b>Price action</b>Trend lines, levels, structure, candles and zones</button>
            @unless ($crypto)<button type="button" class="tg-st-tile" disabled><b>Options &amp; VIX</b>VIX, IV, PCR, OI · soon</button>@endunless
        </div>
        @if ($startIs === 'time')
            @php $bySession = $SB::sessionOf($ir); @endphp
            @if (\App\Domain\MarketData\Sessions\SessionCatalog::sessionStarts($ir['market'] ?? null) !== [])
                <div class="tg-st-line">
                    <div class="tg-bseg" role="group" aria-label="Start by">
                        <button type="button" aria-pressed="{{ $bySession ? 'false' : 'true' }}" wire:click="startKind('time')">Clock time</button>
                        <button type="button" aria-pressed="{{ $bySession ? 'true' : 'false' }}" @unless ($bySession) wire:click="startSession" @endunless>Session</button>
                    </div>
                </div>
            @endif
            @if ($bySession)
                @include('livewire.admin.partials.builder-session')
            @else
            <div class="tg-st-line">
                <span>At</span>
                <label class="sr-only" for="st-time">Start time</label>
                <input id="st-time" type="time" class="tg-st-pill" wire:model.live.blur="ir.setup.0.window.from">
                <span>on</span>
                @include('livewire.admin.partials.builder-days', ['shut' => \App\Domain\MarketData\Sessions\SessionCatalog::clockHours($ir['market'] ?? null) !== null ? ['sat', 'sun'] : []])
            </div>
            @endif
            @include('livewire.admin.partials.builder-clock', ['field' => 'st-time'])
            @if (! $fixed && ! $sided && ! $crypto && ! in_array($bySession['when'] ?? null, ['break', 'range'], true))
                {{-- a clock time has no up or down: the trade's side is chosen here (crypto: on its own step) --}}
                <div class="tg-st-line">
                    <span>and</span>
                    <label class="sr-only" for="st-side">Buy or sell</label>
                    <select id="st-side" class="tg-st-pill" wire:model.live="ir.side">
                        @if (($ir['side'] ?? 'both') === 'both')<option value="both">pick buy or sell…</option>@endif
                        <option value="long">buy</option>
                        <option value="short">sell</option>
                    </select>
                    <span>or let Buy if / Sell if below decide</span>
                </div>
            @endif
        @elseif ($startIs === 'price')
            @include('livewire.admin.partials.builder-price')
        @elseif ($startIs === 'indicator' && $plainStart !== null)
            {{-- crypto (owner 23 Dec 2026: "Start the trade when a 15-minute candle closes above the 20-period average line
                 (EMA 20)" — builder English like this): one sentence of pills, the rule read back in full, what each choice
                 means. The line box also offers "EMA crosses EMA" (Mark Library EMA, several EMAs). --}}
            @php
                $blk = $ir['setup'][0]['block']; $pair = $blk === 'ema_cross';
                $cs = $blocks[$blk]['params']['condition']['plain']; $tfw = $vocabularyAll['timeframe_words'];
                $cond = $ir['setup'][0]['params']['condition'] ?? 'cross_with_direction';
            @endphp
            @php
                $lineBox = '<label class="sr-only" for="st-ind">Line</label><select id="st-ind" class="tg-st-pill" x-on:change="$wire.startKind($event.target.value)">'
                    .'<option value="ema"'.($blk === 'ema' ? ' selected' : '').'>EMA</option><option value="ema_cross"'.($pair ? ' selected' : '').'>EMA crosses EMA</option><option value="rsi">RSI</option>'
                    .collect($SB::LIBRARY_STARTS)->map(fn ($b) => '<option value="'.$b.'"'.($blk === $b ? ' selected' : '').'>'.e($blocks[$b]['label']).'</option>')->implode('').'</select>';
                $tfBox = '<label class="sr-only" for="p-ir-setup-0-params-tf">Candles</label><select id="p-ir-setup-0-params-tf" class="tg-st-pill" wire:model.live="ir.setup.0.params.tf">'
                    .collect($tfw)->map(fn ($w, $tf) => '<option value="'.e($tf).'">'.e($w).'</option>')->implode('').'</select>';
                $condBox = '<label class="sr-only" for="p-ir-setup-0-params-condition">What it does</label><select id="p-ir-setup-0-params-condition" class="tg-st-pill" wire:model.live="ir.setup.0.params.condition">'
                    .collect($cs)->map(fn ($c, $v) => '<option value="'.e($v).'">'.e($c['label']).'</option>')->implode('')
                    .(isset($cs[$cond]) ? '' : '<option value="'.e($cond).'">'.e($blocks[$blk]['params']['condition']['labels'][$cond] ?? $cond).'</option>').'</select>';
                $num = fn (string $k, string $label, int $min) => '<label class="sr-only" for="p-ir-setup-0-params-'.$k.'">'.$label.'</label><input id="p-ir-setup-0-params-'.$k.'" type="number" min="'.$min.'" max="1000" class="tg-st-pill tg-st-num" wire:model.live.blur="ir.setup.0.params.'.$k.'">';
            @endphp
            <div class="tg-st-line">
                @if (in_array($blk, $SB::LIBRARY_STARTS, true))
                    {{-- library starts (owner 24 Dec 2026): MACD cross, Supertrend flip, close outside a Bollinger band --}}
                    {!! $lineBox !!}<span>:</span>
                    @foreach ($SB::sentence($blocks[$blk]) as $part)
                        @if (isset($part['param']))
                            @include('livewire.admin.partials.builder-pill', ['path' => 'ir.setup.0.params.'.$part['param'], 'spec' => $blocks[$blk]['params'][$part['param']], 'only' => null])
                        @else
                            <span>{{ $part['text'] }}</span>
                        @endif
                    @endforeach
                    @if ($blk === 'bands_break')
                        <label class="tg-st-pill"><input type="checkbox" wire:model.live="ir.setup.0.params.fade" class="tg-check"> trade against the move (fade it)</label>
                    @endif
                @elseif ($pair)
                    {!! $lineBox !!}<span>: when the EMA</span>{!! $num('fast', 'Fast EMA', 2) !!}{!! $condBox !!}<span>the EMA</span>{!! $num('slow', 'Slow EMA', 3) !!}<span>on</span>{!! $tfBox !!}<span>candles</span>
                @else
                    <span>When a</span>{!! $tfBox !!}<span>candle</span>{!! $condBox !!}<span>the</span>{!! $lineBox !!}<span>of the last</span>{!! $num('period', 'Candles', 2) !!}<span>candles</span>
                @endif
            </div>
            @include('livewire.admin.partials.builder-clock', ['field' => 'f-ir-setup-0-params-'])
            <p class="tg-st-story tg-st-said" data-said><b>Start the trade</b> when {{ $plainStart }}.{{ in_array($cond, ['above', 'below'], true) && (int) ($ir['max_trades_per_day'] ?? 1) === 1 ? ' With 1 trade a day, that is the first such close each day.' : '' }}</p>
            <ul class="tg-st-means">
                @foreach ($cs as $v => $c)<li @if ($v === $cond) class="on" @endif><b>{{ $c['label'] }}</b>: {{ $c['means'] }}</li>@endforeach
            </ul>
            @foreach ($startNotes as $note)<p class="tg-st-help" data-note>{{ $note }}</p>@endforeach
        @elseif ($startIs === 'indicator')
            @php $st = $ir['setup'][0]; $def = $blocks[$st['block']]; @endphp
            <div class="tg-st-line">
                <label class="sr-only" for="st-ind">Indicator</label>
                <select id="st-ind" class="tg-st-pill" x-on:change="$wire.startKind($event.target.value)">
                    <option value="ema" @selected($st['block'] === 'ema')>EMA</option>
                    <option value="ema_cross" @selected($st['block'] === 'ema_cross')>EMA crosses EMA</option>
                    <option value="rsi" @selected($st['block'] === 'rsi')>RSI</option>
                    @foreach ($SB::LIBRARY_STARTS as $lb)<option value="{{ $lb }}" @selected($st['block'] === $lb)>{{ $blocks[$lb]['label'] }}</option>@endforeach
                </select>
                @foreach ($SB::sentence($def) as $k => $part)
                    @if (isset($part['param']))
                        @include('livewire.admin.partials.builder-pill', ['path' => 'ir.setup.0.params.'.$part['param'], 'spec' => $def['params'][$part['param']], 'only' => $part['param'] === 'condition' ? ['cross_up', 'cross_down', 'cross_with_direction', 'above', 'below'] : null])
                    @else
                        <span>{{ $part['text'] }}</span>
                    @endif
                @endforeach
                @if ($st['block'] === 'bands_break')
                    <label class="tg-st-pill"><input type="checkbox" wire:model.live="ir.setup.0.params.fade" class="tg-check"> trade against the move (fade it)</label>
                @endif
            </div>
            @include('livewire.admin.partials.builder-clock', ['field' => 'f-ir-setup-0-params-'])
            @foreach ($startNotes as $note)<p class="tg-st-help" data-note>{{ $note }}</p>@endforeach
        @elseif ($startIs === 'custom')
            <div class="tg-st-line">
                <span>Your {{ count($ir['setup']) }} steps: {{ \Illuminate\Support\Str::after($story['start'], 'Start when ') }} You can change them on the next page.</span>
            </div>
        @endif
    </section>

    {{-- crypto 2 · Only if (owner 23 Dec 2026, several EMAs): checks that must all be true at the start, each on its own
         candles (e.g. the fixed 15-minute EMA 200); kept as the rule's one 'any' box --}}
    @if ($crypto)
        @php $oi = $SB::onlyIfBox($ir); $oiLines = $oi === null ? [] : $ways[$oi]['all']; @endphp
        <section class="tg-st-card" aria-labelledby="st-oi">
            <h2 id="st-oi"><span class="tg-st-n">2</span>Only if <small class="tg-st-opt">optional · all must be true at the start</small></h2>
            <p class="tg-st-help">Check other lines, each on its own candles. Your fixed 15-minute EMA fits here.</p>
            @foreach ($oiLines as $k => $b)
                @php $def = $blocks[$b['block']] ?? null; @endphp
                @if ($def)
                    <div class="tg-st-line" wire:key="oi-{{ $k }}-{{ $b['block'] }}">
                        @if ($k > 0)<b class="and">and</b>@endif
                        @foreach ($SB::sentence($def, true) as $part)
                            @if (isset($part['param']))
                                @include('livewire.admin.partials.builder-pill', ['path' => "ir.ways.$oi.all.$k.params.".$part['param'], 'spec' => $def['params'][$part['param']], 'only' => $part['param'] === 'expiry' ? \App\Domain\StrategyCompiler\Blocks\OptionCatalog::expiryDays($ir['market'] ?? null) : null, 'tfWords' => $vocabularyAll['timeframe_words']])
                            @else
                                <span>{{ $part['text'] }}</span>
                            @endif
                        @endforeach
                        <button type="button" class="tg-st-x" wire:click="removeOnlyIf({{ $k }})" aria-label="Remove this check">✕</button>
                    </div>
                @endif
            @endforeach
            @if ($oi !== null)
                @include('livewire.admin.partials.builder-clash', ['w' => $oi])
            @endif
            @if (count($oiLines) < 6)
                <button type="button" class="tg-st-add" x-on:click="box = -1; kind = null; item = null; $refs.pick.showModal()">{{ $oiLines === [] ? '+ Add a check' : '+ and also…' }}</button>
            @endif
        </section>
    @endif

    @endunless

    @if ($onWay)
        {{-- crypto Step 3: which way the trade goes, in one tap; "My own checks" opens the Buy if / Sell if boxes --}}
        <section class="tg-st-card" aria-labelledby="wy1">
            <h2 id="wy1">Which way?</h2>
            <p class="tg-st-help">At the start, which way does the trade go?</p>
            <div class="tg-st-tiles" role="group" aria-label="Which way">
                <button type="button" class="tg-st-tile" aria-pressed="{{ $wayIs === 'signal' ? 'true' : 'false' }}" wire:click="setWay('signal')" @disabled(! $canSignal)><b>With the signal</b>{{ $canSignal ? ($startIs === 'price' ? 'Buy or sell as the '.lcfirst($blocks[$ir['setup'][0]['block']]['label']).' says' : 'Buy when it crosses up, sell when it crosses down') : 'A clock time has no up or down: pick one below' }}</button>
                <button type="button" class="tg-st-tile" aria-pressed="{{ $wayIs === 'long' ? 'true' : 'false' }}" wire:click="setWay('long')"><b>Buy only</b>{{ $canSignal ? 'Up signals only' : 'Buy at every start' }}</button>
                <button type="button" class="tg-st-tile" aria-pressed="{{ $wayIs === 'short' ? 'true' : 'false' }}" wire:click="setWay('short')"><b>Sell only</b>{{ $canSignal ? 'Down signals only' : 'Sell at every start' }}</button>
                <button type="button" class="tg-st-tile" aria-pressed="{{ $wayIs === 'own' ? 'true' : 'false' }}" wire:click="setWay('own')"><b>My own checks</b>Buy if / Sell if boxes, AND and OR</button>
            </div>
        </section>
    @endif

    {{-- 2 · Which way? Buy-if / Sell-if boxes (owner 21 Dec 2026): every line in a box must be true; boxes on one side are OR --}}
    @if (! $crypto || ($onWay && $wayIs === 'own'))
    <section class="tg-st-card" aria-labelledby="st2">
        <h2 id="st2"><span class="tg-st-n">2</span>Which way?</h2>
        <p class="tg-st-help">At that moment, check these. All lines in a box must be true.{{ $ways !== [] ? ' Neither? No trade at that start.' : '' }}</p>
        @foreach ($ways as $w => $way)
            @continue($crypto && $way['side'] === 'any')
            @php $n = count(array_filter(array_slice($ways, 0, $w), fn ($x) => $x['side'] === $way['side'])) + 1; @endphp
            @if ($n > 1)<p class="tg-st-or">— or —</p>@endif
            <div class="tg-st-way {{ ['long' => 'buy', 'short' => 'sell', 'any' => ''][$way['side']] }}" wire:key="way-{{ $w }}-{{ $way['side'] }}">
                <div class="tg-st-wayhead">
                    <span class="tag">{{ $sideTag[$way['side']] }}{{ $n > 1 ? ' · way '.$n : '' }}</span>
                    <button type="button" class="tg-st-x" wire:click="removeWay({{ $w }})" aria-label="Remove this box">✕</button>
                </div>
                @foreach ($way['all'] as $k => $b)
                    @php $def = $blocks[$b['block']] ?? null; @endphp
                    @if ($def)
                        <div class="tg-st-line" wire:key="line-{{ $w }}-{{ $k }}-{{ $b['block'] }}">
                            @if ($k > 0)<b class="and">and</b>@endif
                            @foreach ($SB::sentence($def) as $part)
                                @if (isset($part['param']))
                                    @include('livewire.admin.partials.builder-pill', ['path' => "ir.ways.$w.all.$k.params.".$part['param'], 'spec' => $def['params'][$part['param']], 'only' => $part['param'] === 'expiry' ? \App\Domain\StrategyCompiler\Blocks\OptionCatalog::expiryDays($ir['market'] ?? null) : null])
                                @else
                                    <span>{{ $part['text'] }}</span>
                                @endif
                            @endforeach
                            <button type="button" class="tg-st-x" wire:click="removeLine({{ $w }}, {{ $k }})" aria-label="Remove this line">✕</button>
                        </div>
                    @endif
                @endforeach
                @if (count($way['all']) < 6)
                    <button type="button" class="tg-st-add" x-on:click="box = {{ $w }}; kind = null; item = null; $refs.pick.showModal()">{{ $way['all'] === [] ? '+ Add the first line' : '+ and also…' }}</button>
                @endif
                @include('livewire.admin.partials.builder-clash', ['w' => $w])
            </div>
        @endforeach
        @if (count($ways) < 6)
            @if ($fixed)
                <button type="button" class="tg-st-add" wire:click="addWay('any')">+ {{ $ways === [] ? 'Add a Trade if box' : 'Add another way in (or)' }}</button>
            @else
                <button type="button" class="tg-st-add" x-show="! side" x-on:click="side = true">+ {{ $ways === [] ? 'Add a Buy if or Sell if box' : 'Add another way in (or)' }}</button>
                <div class="tg-st-sides" x-show="side" x-cloak>
                    <span>Buy or sell?</span>
                    <button type="button" class="tg-st-btn buy" wire:click="addWay('long')" x-on:click="side = false">▲ Buy</button>
                    <button type="button" class="tg-st-btn sell" wire:click="addWay('short')" x-on:click="side = false">▼ Sell</button>
                    <button type="button" class="tg-st-x" x-on:click="side = false" aria-label="Cancel">✕</button>
                </div>
            @endif
        @endif
    </section>

    @endif

    {{-- 3 · Don't trade when (crypto: Protect the day, on the Exit step) --}}
    @unless ($crypto)
        @include('livewire.admin.partials.builder-guard', ['title' => "Don't trade when", 'numbered' => true])
    @endunless

    {{-- "+ and also…": tap 1 what to check, tap 2 pick it and see its sentence, then add it to the box --}}
    @php
        $boxTag = array_map(fn ($w) => $sideTag[$w['side']], $ways);
    @endphp
    <dialog class="tg-st-pick" x-ref="pick" wire:ignore.self aria-labelledby="pick-h" x-on:click.self="$el.close()"
        x-effect="vals = Object.fromEntries(Object.entries(nums[item] || {}).map(([k, n]) => [k, n.default]))">
        <h3 id="pick-h">
            <button type="button" class="tg-st-back" x-show="kind" x-cloak x-on:click="kind = null; item = null" aria-label="Back">←</button>
            <span x-text="kind ? @js(array_map(fn ($g) => $g[0], $groups))[kind] : 'What to check?'">What to check?</span>
            <button type="button" class="tg-bpick close" x-on:click="$refs.pick.close()" aria-label="Close">✕</button>
        </h3>
        <div class="tg-st-tiles" x-show="! kind" role="group" aria-label="What to check">
            @foreach ($groups as $g => [$title, $hint])
                <button type="button" class="tg-st-tile" x-on:click="kind = '{{ $g }}'; item = @js($groups[$g][2][0] ?? null)"><b>{{ $title }}</b>{{ $hint }}</button>
            @endforeach
        </div>
        @foreach ($groups as $g => [$title, $hint, $items, $soon])
            <div x-show="kind === '{{ $g }}'" x-cloak>
                @if ($items !== [])
                    <div class="tg-st-choose" role="radiogroup" aria-label="Pick the check">
                        @foreach ($items as $name)
                            <button type="button" class="tg-st-li" role="radio" x-on:click="item = '{{ $name }}'" :aria-checked="item === '{{ $name }}'">
                                <b>{{ $blocks[$name]['label'] }}</b><span>{{ $checkExamples[$name] ?? '' }}</span>
                            </button>
                        @endforeach
                    </div>
                    <div class="tg-st-pickfoot">
                        <template x-for="[k, n] in Object.entries(nums[item] || {})" :key="item + k">
                            <label class="tg-st-picknum"><span x-text="n.label"></span>
                                <input type="number" class="tg-st-pill tg-st-num" :min="n.min" :max="n.max" x-model.number="vals[k]">
                            </label>
                        </template>
                        <span class="hint" x-show="! Object.keys(nums[item] || {}).length">You change the settings in the box afterwards.</span>
                        <button type="button" class="tg-st-btn main" x-on:click="box === -1 ? $wire.addOnlyIf(item, vals) : $wire.addLine(box, item, vals); $refs.pick.close()" x-text="box === -1 ? 'Add to Only if' : 'Add to ' + (@js($boxTag)[box] || 'the box')">Add</button>
                    </div>
                @endif
                @if ($soon !== [])
                    <p class="tg-st-soon">Coming soon: {{ implode(', ', $soon) }}</p>
                @endif
            </div>
        @endforeach
    </dialog>

    <div class="tg-st-bar">
        <div>
            @if ($onWay)
                <button type="button" class="tg-st-btn" wire:click="toStart">← Start</button>
                <button type="button" class="tg-st-btn main" wire:click="toSize">Next: how much →</button>
            @elseif ($crypto)
                <button type="button" class="tg-st-btn" wire:click="changeMarket">← Market</button>
                <button type="button" class="tg-st-btn main" wire:click="toWay">Next: which way →</button>
            @elseif ($legs)
                <button type="button" class="tg-st-btn" wire:click="toTrade">← Legs</button>
                <button type="button" class="tg-st-btn main" wire:click="toExits">Next: when to exit →</button>
            @else
                <button type="button" class="tg-st-btn" wire:click="changeMarket">← Market</button>
                <button type="button" class="tg-st-btn main" wire:click="toExits">Next: when to exit →</button>
            @endif
        </div>
    </div>
</div>
