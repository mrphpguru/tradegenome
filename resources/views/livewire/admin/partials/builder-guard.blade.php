{{-- "Don't trade when" (mockup 120) / "Protect the day" (crypto, owner 23 Dec 2026): the day's brakes, from ir.day_limits and
     max_trades_per_day. NSE and MCX show it on Start; crypto on Exit. --}}
@php
    $limits = $ir['day_limits'] ?? [];
    $hasOptions = (bool) $optionsUnderlying;
    $expiryDays = \App\Domain\StrategyCompiler\Blocks\OptionCatalog::expiryDays($ir['market'] ?? null);  // MCX: monthly only
    $crypto = \App\Livewire\Admin\StrategyBuilder::isCrypto($ir);
@endphp
<section class="tg-st-card" aria-labelledby="st3">
    <h2 id="st3">@if ($numbered)<span class="tg-st-n">3</span>@endif{{ $title }}</h2>
    @if ($crypto)
        <p class="tg-st-help">These stop the rule for the rest of the day. Auto trading will need at least one.</p>
    @else
        <div class="tg-st-row">
            <button type="button" class="tg-st-sw" role="switch" aria-checked="false" disabled aria-label="News days (soon)"></button>
            <span class="t">RBI, Budget or CPI day<span class="sub">soon: from our news calendar</span></span>
        </div>
    @endif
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
        <button type="button" class="tg-st-sw" role="switch" aria-checked="{{ isset($limits['max_wins']) ? 'true' : 'false' }}" wire:click="toggleGuard('max_wins')" aria-label="Stop after a win"></button>
        <span class="t">After
            @if (isset($limits['max_wins']))
                <label class="sr-only" for="st-win">Wins</label>
                <input id="st-win" type="number" min="1" max="20" class="tg-st-pill" wire:model.live.blur="ir.day_limits.max_wins">
            @else 1 @endif
            {{ ($limits['max_wins'] ?? 1) === 1 ? 'win' : 'wins' }} today</span>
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
    @if (\App\Livewire\Admin\StrategyBuilder::tradeOf($ir) === null)
        {{-- owner 29 Dec 2026: "Lost 3 × your risk today", the day's trades after charges; one trade's risk (How much) = 1R --}}
        @php
            $riskOne = $crypto ? \App\Domain\StrategyCompiler\Blocks\PerpRules::riskOf($ir['money'] ?? \App\Domain\StrategyCompiler\Blocks\PerpRules::defaults()) : null;
            $sym = $crypto ? (\App\Domain\StrategyCompiler\Blocks\PerpRules::wallet($ir['money']['wallet'] ?? null)['symbol'] ?? '₹') : '';
            $nR = (float) ($limits['max_loss_r'] ?? 3);
        @endphp
        <div class="tg-st-row">
            <button type="button" class="tg-st-sw" role="switch" aria-checked="{{ isset($limits['max_loss_r']) ? 'true' : 'false' }}" wire:click="toggleGuard('max_loss_r')" aria-label="Stop after losing a set amount in a day"></button>
            <span class="t">Lost
                @if (isset($limits['max_loss_r']))
                    <label class="sr-only" for="st-lossr">Times your risk</label>
                    <input id="st-lossr" type="number" min="0.5" max="20" step="0.5" class="tg-st-pill" wire:model.live.blur="ir.day_limits.max_loss_r">
                @else 3 @endif
                × your risk today
                @if ($riskOne)<span class="sub">{{ rtrim(rtrim(number_format($nR, 1), '0'), '.') }} × {{ $sym }}{{ number_format($riskOne) }} = {{ $sym }}{{ number_format($nR * $riskOne) }}, after charges</span>@else<span class="sub">after charges; one trade's risk = 1R</span>@endif
            </span>
        </div>
    @endif
    @if ($hasOptions)
        <div class="tg-st-row">
            <button type="button" class="tg-st-sw" role="switch" aria-checked="{{ isset($limits['skip_expiry']) ? 'true' : 'false' }}" wire:click="toggleGuard('skip_expiry')" aria-label="Skip expiry day"></button>
            <span class="t">It is the
                @if (isset($limits['skip_expiry']) && count($expiryDays) > 1)
                    <label class="sr-only" for="st-exp">Which expiry</label>
                    <select id="st-exp" class="tg-st-pill" wire:model.live="ir.day_limits.skip_expiry"><option value="week">weekly</option><option value="month">monthly</option></select>
                @else {{ $expiryDays[0] === 'week' ? 'weekly' : 'monthly' }} @endif
                expiry day</span>
        </div>
    @endif
    @php
        // owner 28 Dec 2026 ("it tells when not to trade, that screen we have"): the market checks of Only if that say when NOT to
        // trade, shown here too in "skip when" words; they stay set in Only if (one rule, two places to read it)
        $MC = \App\Domain\StrategyCompiler\Blocks\MarkCatalog::class;
        $tfw = fn ($t) => strtoupper((string) $t) === '1D' ? 'daily' : strtoupper((string) $t);
        $skips = collect($ir['ways'] ?? [])->flatMap(fn ($w) => $w['all'] ?? [])->map(function ($c) use ($MC, $tfw, $ir) {
            $p = $c['params'] ?? [];

            return match ($c['block'] ?? '') {
                'range_size' => (fn ($n) => 'The '.$n.(str_contains(strtolower($n), 'range') ? '' : ' range'))(preg_replace('/^the /', '', $MC::name((string) (($p['range'] ?? ['session:asia'])[0])))).' is under '.($p['min_atr'] ?? 0.2).' or over '.($p['max_atr'] ?? 1).' × the '.$tfw($p['tf'] ?? '1d').' ATR',
                'adx_level' => 'The '.$tfw($p['tf'] ?? '1h').' ADX('.($p['period'] ?? 14).') is '.(($p['side'] ?? 'above') === 'below' ? 'at or above ' : 'at or below ').($p['level'] ?? 25).(($p['side'] ?? '') === 'below' ? ' (a trending market)' : ' (a sideways market)'),
                'atr_level' => 'The '.$tfw($p['tf'] ?? '15m').' ATR('.($p['period'] ?? 14).') is '.(($p['side'] ?? 'above') === 'above' ? 'at or below ' : 'at or above ').($p['points'] ?? 20).' points',
                default => null,
            };
        })->filter()->unique()->values();
    @endphp
    @foreach ($skips as $line)
        <div class="tg-st-row">
            <button type="button" class="tg-st-sw" role="switch" aria-checked="true" disabled aria-label="Skip when (set in Only if)"></button>
            <span class="t">{{ $line }}<span class="sub">set in Only if on the Start step</span></span>
        </div>
    @endforeach
</section>

