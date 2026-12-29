{{-- Crypto Step 4 "How much goes into one trade?" (owner 23 Dec 2026: "trade size fixed or %", "default 1×", "default INR";
     mockup 122 v2). Every choice and number comes from THE crypto perpetual library, config/perp_rules.json (PerpRules). --}}
@php
    $P = \App\Domain\StrategyCompiler\Blocks\PerpRules::class;
    $cfg = $P::all();
    $m = $ir['money'] ?? $P::defaults();
    $wallet = $P::wallet($m['wallet']) ?? $P::wallet($cfg['default_wallet']);
    $mode = $m['size']['mode'] ?? $cfg['default_size_mode'];
    $lev = (float) ($m['leverage'] ?? $cfg['leverage']['default']);
    $risk = $P::riskOf($m);
    $fee = $P::feePerFill($ir['market'] ?? null);
    $liq = 100 * $P::liquidationDistance($lev);
    $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $story = $trigger ?? ['start' => '', 'ways' => [], 'neither' => '', 'guard' => ''];
@endphp
<div class="tg-st" wire:key="stage-size" x-data="{ view: 'story', copied: false }">
    <div>
        <p class="tg-st-step">Step 4 of 6 · Crypto · {{ $here['asset']['name'] ?? '' }}</p>
        <h1>How much goes into one trade?</h1>
    </div>
    @include('livewire.admin.partials.builder-steps')
    @if (! empty($ir['source']['steps']['size']))
        {{-- owner 29 Dec 2026: the program fills this screen from the video and says what it read (or that it used our default) --}}
        <section aria-label="From the video" class="space-y-1 rounded-2xl border border-emerald-200 bg-emerald-50/60 px-4 py-3">
            @foreach ($ir['source']['steps']['size'] as $line)<p class="text-sm text-emerald-900">{{ $line }}</p>@endforeach
        </section>
    @endif

    <section class="tg-st-box" aria-label="The rule so far">
        <p class="tg-st-story" data-story>
            @if ($story['start'] !== '')<b>Start</b> {{ \Illuminate\Support\Str::after($story['start'], 'Start ') }}@endif
            @foreach ($story['ways'] as $wline) {{ $wline }}@endforeach
            <b>Size</b> {{ $wallet['name'] }}, {{ $mode === 'pct' ? $fmt($m['size']['value']).'% of the wallet' : $wallet['symbol'].$fmt($m['size']['value']) }} at risk a trade, {{ $fmt($lev) }}× leverage.
        </p>
    </section>

    <section class="tg-st-card" aria-labelledby="sz1">
        <h2 id="sz1">Wallet</h2>
        <p class="tg-st-help">The CoinDCX wallet the trade's margin comes from. Results show in its money.</p>
        <div class="tg-st-tiles" role="group" aria-label="Wallet">
            @foreach ($cfg['wallets'] as $id => $w)
                <button type="button" class="tg-st-tile" aria-pressed="{{ $m['wallet'] === $id ? 'true' : 'false' }}" wire:click="setWallet('{{ $id }}')"><b>{{ $w['name'] }}</b>{{ $w['currency'] }}{{ $id === $cfg['default_wallet'] ? ' · default' : '' }}</button>
            @endforeach
        </div>
    </section>

    <section class="tg-st-card" aria-labelledby="sz2">
        <h2 id="sz2">Size</h2>
        <p class="tg-st-help">If the stop is hit, this is about the most one trade loses, fees included. We work out the quantity from the stop at each trade.</p>
        <div class="tg-st-tiles" role="group" aria-label="Size">
            @foreach ($cfg['size_modes'] as $id => $sm)
                <button type="button" class="tg-st-tile" aria-pressed="{{ $mode === $id ? 'true' : 'false' }}" wire:click="setSizeMode('{{ $id }}')"><b>{{ $sm['name'] }}</b>{{ $sm['words'] }}</button>
            @endforeach
        </div>
        <div class="tg-st-line">
            <span>Risk</span>
            @if ($mode === 'fixed')<span>{{ $wallet['symbol'] }}</span>@endif
            <label class="sr-only" for="sz-v">Risk per trade</label>
            <input id="sz-v" type="number" class="tg-st-pill" min="{{ $cfg['size_modes'][$mode]['min'] }}" max="{{ $cfg['size_modes'][$mode]['max'] }}" step="any" wire:model.live.blur="ir.money.size.value">
            <span>{{ $mode === 'pct' ? '% of the wallet per trade' : 'per trade' }}</span>
        </div>
        <div class="tg-st-line">
            <span>The test starts with</span>
            <span>{{ $wallet['symbol'] }}</span>
            <label class="sr-only" for="sz-w">Test wallet</label>
            <input id="sz-w" type="number" class="tg-st-pill" style="width:7.5rem" min="{{ $cfg['test_wallet']['min'] }}" step="any" wire:model.live.blur="ir.money.test_wallet">
            <span>in the wallet</span>
        </div>
    </section>

    <section class="tg-st-card" aria-labelledby="sz3">
        <h2 id="sz3">Leverage</h2>
        <p class="tg-st-help">Leverage changes the margin held, not your risk. At 1× the full value is held and a normal move can't liquidate it.</p>
        <div class="tg-st-line">
            <span>Leverage</span>
            <label class="sr-only" for="sz-l">Leverage</label>
            <select id="sz-l" class="tg-st-pill" x-on:change="$wire.setLeverage(parseInt($event.target.value))">
                @foreach ($cfg['leverage']['choices'] as $x)<option value="{{ $x }}" @selected((float) $x === $lev)>{{ $x }}×</option>@endforeach
            </select>
        </div>
        <ul class="tg-st-grid" aria-label="What this means">
            <li><b>{{ $wallet['symbol'] }}{{ $fmt($risk) }}</b>at risk a trade{{ $mode === 'pct' ? ' (at the start)' : '' }}</li>
            <li><b>{{ $fmt(100 / max(1, $lev)) }}%</b>of the trade value held as margin</li>
            <li><b>{{ $fmt($liq) }}%</b>move to liquidation (estimate)</li>
            <li><b>{{ $fmt(2 * 100 * $fee) }}%</b>fees in + out of the trade value</li>
        </ul>
        <p class="tg-st-help">{{ $cfg['liquidation_note'] }} {{ $cfg['leverage']['note'] }} The backtest counts any trade whose stop sits past liquidation.</p>
    </section>

    <div class="tg-st-bar">
        <div>
            <button type="button" class="tg-st-btn" wire:click="toWay">← Which way</button>
            <button type="button" class="tg-st-btn main" wire:click="toExits">Next: when to exit →</button>
        </div>
    </div>
</div>
