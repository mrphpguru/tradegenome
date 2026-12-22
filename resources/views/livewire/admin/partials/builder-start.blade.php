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
        'indicator' => ['Indicator', 'RSI, EMA, ATR', ['rsi_level', 'price_vs_ema', 'atr_level'], ['VWAP', 'Supertrend', 'MACD', 'Bollinger']],
        'price' => ['Price', 'Above / below a level: previous day high, low', ['price_vs_level'], ['Round numbers', "Today's open"]],
        'candle' => ['Candle', 'Green / red', ['candle_colour'], ['Big body', 'Inside bar']],
        'options' => ['Options & VIX', 'India VIX, ATM IV, PCR, OI', [], ['India VIX', 'ATM IV', 'PCR', 'OI']],
        'day' => ['Day', 'Between times'.($hasOptions ? ', expiry day' : ''), array_values(array_filter(['time_between', $hasOptions ? 'expiry_day' : null])), ['Monday only', 'Gap up / down']],
        'trend' => ['Trend', 'Fast EMA over slow EMA', ['ema_pair'], ['Higher highs', '1D bias up / down']],
    ];
    $sideTag = ['long' => '▲ Buy if', 'short' => '▼ Sell if', 'any' => 'Trade if'];
    $story = $trigger ?? ['start' => '', 'ways' => [], 'neither' => '', 'guard' => ''];
@endphp
<div class="tg-st" x-data="{ view: 'story', box: 0, kind: null, item: null, side: false, copied: false }">
    <div>
        <p class="tg-st-step">Step {{ $legs ? '3 of 5' : '2 of 4' }} · {{ $here ? $here['asset']['name'] : strtoupper($ir['market'] ?? '') }}{{ $legs ? ' options' : '' }}</p>
        <h1>When should the trade start?</h1>
    </div>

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
    <section class="tg-st-card" aria-labelledby="st1">
        <h2 id="st1"><span class="tg-st-n">1</span>Start</h2>
        <p class="tg-st-help">The moment we look.</p>
        <div class="tg-st-tiles" role="group" aria-label="Start with">
            <button type="button" class="tg-st-tile" aria-pressed="{{ $startIs === 'time' ? 'true' : 'false' }}" wire:click="startKind('time')"
                @if ($startIs === 'custom') wire:confirm="Your steps are replaced by one start at a time. Go on?" @endif><b>At a time</b>{{ ($ir['tz'] ?? '') === 'Asia/Kolkata' ? \App\Livewire\Admin\StrategyBuilder::firstClock($ir['market'] ?? null) : '08:00' }}, every chosen day</button>
            <button type="button" class="tg-st-tile" aria-pressed="{{ $startIs === 'indicator' ? 'true' : 'false' }}" wire:click="startKind('indicator')"
                @if ($startIs === 'custom') wire:confirm="Your steps are replaced by one indicator start. Go on?" @endif><b>Indicator</b>EMA cross, RSI cross</button>
            <button type="button" class="tg-st-tile" disabled><b>Price action</b>Opening range, previous day · soon</button>
            <button type="button" class="tg-st-tile" disabled><b>Options &amp; VIX</b>VIX, IV, PCR, OI · soon</button>
        </div>
        @if ($startIs === 'time')
            <div class="tg-st-line">
                <span>At</span>
                <label class="sr-only" for="st-time">Start time</label>
                <input id="st-time" type="time" class="tg-st-pill" wire:model.live.blur="ir.setup.0.window.from">
                <span>on</span>
                <label class="sr-only" for="st-days">Days</label>
                <select id="st-days" class="tg-st-pill" x-on:change="$wire.setDays($event.target.value)">
                    <option value="weekdays" @selected($dayPreset === 'weekdays')>Mon–Fri</option>
                    <option value="all" @selected($dayPreset === 'all')>Every day</option>
                    @foreach ($days as $dn)<option value="{{ $dn }}" @selected($dayPreset === $dn)>{{ ucfirst($dn) }} only</option>@endforeach
                    @if ($dayPreset === 'custom')<option value="custom" selected>{{ implode(', ', array_map('ucfirst', $ir['days'])) }}</option>@endif
                </select>
            </div>
            @if (! $fixed && ! $sided)
                {{-- a clock time has no up or down: the trade's side is chosen here --}}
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
        @elseif ($startIs === 'indicator')
            @php $st = $ir['setup'][0]; $def = $blocks[$st['block']]; @endphp
            <div class="tg-st-line">
                <label class="sr-only" for="st-ind">Indicator</label>
                <select id="st-ind" class="tg-st-pill" x-on:change="$wire.startKind($event.target.value)">
                    <option value="ema" @selected($st['block'] === 'ema')>EMA</option>
                    <option value="rsi" @selected($st['block'] === 'rsi')>RSI</option>
                </select>
                @foreach ($SB::sentence($def) as $k => $part)
                    @if (isset($part['param']))
                        @include('livewire.admin.partials.builder-pill', ['path' => 'ir.setup.0.params.'.$part['param'], 'spec' => $def['params'][$part['param']], 'only' => $part['param'] === 'condition' ? ['cross_up', 'cross_down', 'cross_with_direction', 'above', 'below'] : null])
                    @else
                        <span>{{ $part['text'] }}</span>
                    @endif
                @endforeach
            </div>
        @elseif ($startIs === 'custom')
            <div class="tg-st-line">
                <span>Your {{ count($ir['setup']) }} steps: {{ \Illuminate\Support\Str::after($story['start'], 'Start when ') }} You can change them on the next page.</span>
            </div>
        @endif
    </section>

    {{-- 2 · Which way? Buy-if / Sell-if boxes (owner 21 Dec 2026): every line in a box must be true; boxes on one side are OR --}}
    <section class="tg-st-card" aria-labelledby="st2">
        <h2 id="st2"><span class="tg-st-n">2</span>Which way?</h2>
        <p class="tg-st-help">At that moment, check these. All lines in a box must be true.{{ $ways !== [] ? ' Neither? No trade at that start.' : '' }}</p>
        @foreach ($ways as $w => $way)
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
                                    @include('livewire.admin.partials.builder-pill', ['path' => "ir.ways.$w.all.$k.params.".$part['param'], 'spec' => $def['params'][$part['param']], 'only' => null])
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

    {{-- 3 · Don't trade when --}}
    <section class="tg-st-card" aria-labelledby="st3">
        <h2 id="st3"><span class="tg-st-n">3</span>Don't trade when</h2>
        <div class="tg-st-row">
            <button type="button" class="tg-st-sw" role="switch" aria-checked="false" disabled aria-label="News days (soon)"></button>
            <span class="t">RBI, Budget or CPI day<span class="sub">soon: from our news calendar</span></span>
        </div>
        <div class="tg-st-row">
            <button type="button" class="tg-st-sw" role="switch" aria-checked="true" disabled aria-label="Trades a day (always on)"></button>
            <span class="t">Already
                <label class="sr-only" for="st-max">Trades a day</label>
                <input id="st-max" type="number" min="1" max="20" class="tg-st-pill" wire:model.live.blur="ir.max_trades_per_day">
                {{ ($ir['max_trades_per_day'] ?? 1) === 1 ? 'trade' : 'trades' }} today</span>
        </div>
        <div class="tg-st-row">
            <button type="button" class="tg-st-sw" role="switch" aria-checked="{{ isset($limits['max_losses']) ? 'true' : 'false' }}" wire:click="toggleGuard('max_losses')" aria-label="Stop after losses"></button>
            <span class="t">After
                @if (isset($limits['max_losses']))
                    <label class="sr-only" for="st-loss">Losses</label>
                    <input id="st-loss" type="number" min="1" max="20" class="tg-st-pill" wire:model.live.blur="ir.day_limits.max_losses">
                @else 2 @endif
                losses today</span>
        </div>
        <div class="tg-st-row">
            <button type="button" class="tg-st-sw" role="switch" aria-checked="{{ isset($limits['wait_after_stop_min']) ? 'true' : 'false' }}" wire:click="toggleGuard('wait_after_stop_min')" aria-label="Wait after a stop-out"></button>
            <span class="t">Within
                @if (isset($limits['wait_after_stop_min']))
                    <label class="sr-only" for="st-wait">Minutes</label>
                    <input id="st-wait" type="number" min="1" max="600" class="tg-st-pill" wire:model.live.blur="ir.day_limits.wait_after_stop_min">
                @else 15 @endif
                min of a stop-out</span>
        </div>
        @if ($hasOptions)
            <div class="tg-st-row">
                <button type="button" class="tg-st-sw" role="switch" aria-checked="{{ isset($limits['skip_expiry']) ? 'true' : 'false' }}" wire:click="toggleGuard('skip_expiry')" aria-label="Skip expiry day"></button>
                <span class="t">It is the
                    @if (isset($limits['skip_expiry']))
                        <label class="sr-only" for="st-exp">Which expiry</label>
                        <select id="st-exp" class="tg-st-pill" wire:model.live="ir.day_limits.skip_expiry"><option value="week">weekly</option><option value="month">monthly</option></select>
                    @else weekly @endif
                    expiry day</span>
            </div>
        @endif
    </section>

    {{-- "+ and also…": tap 1 what to check, tap 2 pick it and see its sentence, then add it to the box --}}
    @php $boxTag = array_map(fn ($w) => $sideTag[$w['side']], $ways); @endphp
    <dialog class="tg-st-pick" x-ref="pick" aria-labelledby="pick-h" x-on:click.self="$el.close()">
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
                        <span class="hint">You change the numbers in the box afterwards.</span>
                        <button type="button" class="tg-st-btn main" x-on:click="$wire.addLine(box, item); $refs.pick.close()" x-text="'Add to ' + (@js($boxTag)[box] || 'the box')">Add</button>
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
            @if ($legs)
                <button type="button" class="tg-st-btn" wire:click="toTrade">← Legs</button>
            @else
                <button type="button" class="tg-st-btn" wire:click="changeMarket">← Market</button>
            @endif
            <button type="button" class="tg-st-btn main" wire:click="toExits">Next: when to exit →</button>
        </div>
    </div>
</div>
