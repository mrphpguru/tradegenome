{{-- THE MCX view (owner 20 Dec 2026: a separate view per market, same engine and libraries). Step 2 for MCX futures options and hybrid (owner 20 Dec 2026: the Opstra-style tester's screen, slimmed): a price
     strip, one row of templates, a compact legs table and the payoff; the chain opens as a pop-up; Greeks, costs,
     adjustments and replay sit in the payoff's tabs. Every choice is a rule from the option libraries (SC-1 R19). --}}
@php
    $trade = \App\Livewire\Admin\StrategyBuilder::tradeOf($ir) ?? 'options';
    $legs = $ir['position']['legs'] ?? [];
    $pack = $here['pack']['id'] ?? 'nse';
    $size = $optionsUnderlying ? \App\Domain\StrategyCompiler\Blocks\OptionCatalog::size($optionsUnderlying, $ir['position']['size'] ?? null) : null;
@endphp
<div class="space-y-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Step 2 of 5 · What you trade</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">{{ $size['name'] ?? ($here['asset']['name'] ?? '') }} {{ $trade === 'hybrid' ? 'hybrid: future + options' : 'options' }}</h1>
            @if ($size && ($size['lot_words'] ?? '') !== '')<p class="mt-1 text-sm text-slate-500">One lot = {{ $size['lot_words'] }}. Priced from the main contract's option chain.</p>@endif
        </div>
        <button type="button" class="{{ $btn }}" wire:click="changeMarket" wire:confirm="If you pick another market, the option legs start again.">Change market</button>
    </div>

    {{-- the price strip: filled from the newest stored chain once the legs are priced --}}
    <dl class="tg-strip" data-pay-strip aria-live="polite">
        <div><dt>Future, near month</dt><dd data-strip="future">—</dd></div>
        <div><dt>ATM strike</dt><dd data-strip="atm">—</dd></div>
        <div><dt>Option expiry (on the future)</dt><dd data-strip="expiry">—</dd></div>
        <div><dt>ATM vol (est.)</dt><dd data-strip="iv">—</dd></div>
        <div><dt>Lot</dt><dd data-strip="lot">—</dd></div>
        <div><dt>Prices stored</dt><dd data-strip="asof">—</dd></div>
    </dl>

    <div class="grid gap-4 lg:grid-cols-12">
        @include('livewire.admin.partials.markets.legs-card')
        <div class="lg:col-span-6">
            <livewire:admin.builder-payoff :ir="$ir" :key="'payoff-trade'" />
        </div>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-slate-500">Next: when to open it (a time from MCX hours, day or evening, or a chart signal) and when to close it.</p>
        <button type="button" wire:click="toRule" @disabled($legs === []) class="inline-flex min-h-10 items-center justify-center rounded-xl bg-primary-600 px-4 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-40">Next: when to open it →</button>
    </div>
</div>
