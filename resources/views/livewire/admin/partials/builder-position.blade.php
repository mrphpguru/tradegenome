{{-- What you trade (multi-leg plan M2, mockup 119 step 2): the chart itself, or option legs. Every choice comes from the
     option libraries (SC-1 R19: config/option_rules.json, positions.json via OptionCatalog); a strike or expiry is always
     a rule, never a fixed number, so the legs work on any day. Needs: $ir, $card, $head, $btn, $iconBtn, $input, $lbl,
     $optionsUnderlying, $optionTemplates, $strikeRules, $expiryRules, $priceModes. --}}
@php
    $pos = $ir['position'] ?? null;
    $legs = $pos['legs'] ?? [];
    $isOptions = ($pos['instrument'] ?? null) === 'options';
    $field = 'min-h-9 rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500';
    $kinds = ['CE' => 'Call', 'PE' => 'Put', 'FUT' => 'Future', 'signal' => 'With the signal', 'signal_opposite' => 'Against the signal', 'signal_future' => 'Future with the signal'];
    $exitNames = ['loss_inr' => 'Loss reaches ₹', 'profit_inr' => 'Profit reaches ₹', 'loss_pct_of_premium' => 'Loss reaches % of premium', 'profit_pct_of_premium' => 'Profit reaches % of premium'];
    $setNames = $exitNames + ['before_expiry_days' => 'Days before expiry', 'lock_inr' => 'Lock in profit once it reaches ₹', 'lock_pct_of_premium' => 'Lock in profit once it reaches % of premium', 'half_inr' => 'Take half off at ₹', 'half_pct_of_premium' => 'Take half off at % of premium'];
    $legWays = array_filter(array_map(fn ($lg) => \App\Domain\StrategyCompiler\Blocks\OptionCatalog::legRule($pos, $lg), $legs));
    $tag = 'inline-flex items-center rounded-md border border-dashed border-slate-300 px-1.5 py-0.5 text-[11px] text-slate-500';
@endphp
<section class="{{ $card }}" aria-labelledby="pos-h">
    <div class="{{ $head }}">
        <h2 id="pos-h" class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">What you trade</h2>
        <div class="tg-bseg" role="group" aria-label="What you trade">
            <button type="button" wire:click="tradeChart" aria-pressed="{{ $isOptions ? 'false' : 'true' }}">{{ strtoupper($ir['market']) }} chart</button>
            <button type="button" wire:click="useTemplate('buy_one')" aria-pressed="{{ $isOptions ? 'true' : 'false' }}" @if ($isOptions) disabled @endif>{{ $optionsUnderlying['name'] }} options</button>
        </div>
    </div>
    @if (! $isOptions)
        <p class="px-5 py-4 text-sm text-slate-600">The trade is on the {{ strtoupper($ir['market']) }} chart: entry, stop and target below. Pick <b>options</b> to trade legs instead; the steps above still decide <i>when</i>.</p>
    @else
        <div class="space-y-4 px-5 py-4">
            {{-- the legs are made on step 2 (what you trade); here only their summary and the position's exits --}}
            <div class="flex flex-wrap items-center gap-2">
                <ul class="min-w-0 grow space-y-1 text-sm text-slate-700">
                    @foreach ($legs as $lg)<li>{{ ucfirst(\App\Domain\StrategyCompiler\Blocks\OptionCatalog::legWords($lg)) }}</li>@endforeach
                </ul>
                <button type="button" class="{{ $btn }}" wire:click="toTrade">Change the legs</button>
            </div>

            <div class="space-y-2 border-t border-slate-100 pt-3">
                <p class="{{ $lbl }}">Close the whole position early when…</p>
                @foreach ($pos['exits'] ?? [] as $j => $x)
                    <div class="flex flex-wrap items-end gap-2" wire:key="pexit-{{ $j }}">
                        <label for="px-{{ $j }}" class="pb-2 text-sm text-slate-700">{{ $setNames[$x['kind']] ?? $x['kind'] }}</label>
                        <input id="px-{{ $j }}" type="number" min="0" step="any" wire:model.live.debounce.400ms="ir.position.exits.{{ $j }}.value" class="{{ $field }} w-28">
                        @isset($x['keep'])
                            <label for="pk-{{ $j }}" class="pb-2 text-sm text-slate-700">never below</label>
                            <input id="pk-{{ $j }}" type="number" min="0" step="any" wire:model.live.debounce.400ms="ir.position.exits.{{ $j }}.keep" class="{{ $field }} w-28">
                        @endisset
                        <button type="button" class="{{ $iconBtn }}" wire:click="removePositionExit({{ $j }})" aria-label="Remove this exit">✕</button>
                    </div>
                @endforeach
                @if (count($pos['exits'] ?? []) < 4)
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($exitNames as $k => $name)
                            <button type="button" class="{{ $btn }}" wire:click="addPositionExit('{{ $k }}')">+ {{ str_replace(' reaches', '', $name) }}</button>
                        @endforeach
                    </div>
                @endif
                @foreach ($legWays as $i => $way)
                    <p class="text-sm text-slate-700">Leg {{ $i + 1 }}: {{ \App\Domain\StrategyCompiler\Blocks\OptionCatalog::legRuleWords($way) }}</p>
                @endforeach
                <button type="button" class="{{ $btn }}" wire:click="toExits">Change when it ends</button>
                <p class="text-xs text-slate-500">The chart's own exits (time exit, stop, target) close it too.</p>
            </div>

            <div class="flex flex-wrap items-end gap-2 border-t border-slate-100 pt-3">
                <div class="flex min-w-0 flex-col gap-1">
                    <label for="pprices" class="{{ $lbl }}">tests price the legs with</label>
                    <select id="pprices" wire:model.live="ir.position.prices" class="{{ $field }} pr-8">
                        @foreach ($priceModes as $m)<option value="{{ $m['id'] }}">{{ $m['name'] }}</option>@endforeach
                    </select>
                </div>
                <p class="w-full text-xs text-slate-500">{{ collect($priceModes)->firstWhere('id', $pos['prices'] ?? 'intraday')['about'] ?? '' }}</p>
            </div>
        </div>
    @endif
</section>
