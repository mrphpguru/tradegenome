{{-- What you trade (multi-leg plan M2, mockup 119 step 2): the chart itself, or option legs. Every choice comes from the
     option libraries (SC-1 R19: config/option_rules.json, positions.json via OptionCatalog); a strike or expiry is always
     a rule, never a fixed number, so the legs work on any day. Needs: $ir, $card, $head, $btn, $iconBtn, $input, $lbl,
     $optionsUnderlying, $optionTemplates, $strikeRules, $expiryRules, $priceModes. --}}
@php
    $pos = $ir['position'] ?? null;
    $legs = $pos['legs'] ?? [];
    $isOptions = ($pos['instrument'] ?? null) === 'options';
    $field = 'min-h-9 rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500';
    $kinds = ['CE' => 'Call', 'PE' => 'Put', 'FUT' => 'Future', 'signal' => 'With the signal', 'signal_opposite' => 'Against the signal'];
    $exitNames = ['loss_inr' => 'Loss reaches ₹', 'profit_inr' => 'Profit reaches ₹', 'loss_pct_of_premium' => 'Loss reaches % of premium', 'profit_pct_of_premium' => 'Profit reaches % of premium'];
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
            <div class="space-y-1.5">
                <p class="{{ $lbl }}">Start from a template <span class="{{ $tag }}">from the library</span></p>
                @foreach (['options' => 'Options', 'hybrid' => 'Hybrid: a future with option hedges'] as $grp => $grpName)
                    <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="{{ $grpName }} templates">
                        <span class="w-full text-xs text-slate-500">{{ $grpName }}</span>
                        @foreach ($optionTemplates as $t)
                            @continue(($t['group'] ?? 'options') !== $grp)
                            <button type="button" class="tg-bpick" aria-pressed="{{ ($pos['template'] ?? null) === $t['id'] ? 'true' : 'false' }}" wire:click="useTemplate('{{ $t['id'] }}')">{{ $t['name'] }}</button>
                        @endforeach
                    </div>
                @endforeach
            </div>

            <div class="space-y-2" role="list" aria-label="Legs">
                @foreach ($legs as $i => $lg)
                    @php
                        $sr = collect($strikeRules)->firstWhere('id', $lg['strike']['rule'] ?? null);
                        $er = collect($expiryRules)->firstWhere('id', $lg['expiry']['rule'] ?? null);
                        $base = "ir.position.legs.$i";
                    @endphp
                    <div class="tg-leg rounded-xl border border-slate-200 p-3" role="listitem" wire:key="leg-{{ $i }}-{{ count($legs) }}">
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-semibold text-slate-900">Leg {{ $i + 1 }}</span>
                            <div class="tg-bseg" role="group" aria-label="Leg {{ $i + 1 }} buy or sell">
                                <button type="button" wire:click="$set('{{ $base }}.side', 'buy')" aria-pressed="{{ $lg['side'] === 'buy' ? 'true' : 'false' }}">Buy</button>
                                <button type="button" wire:click="$set('{{ $base }}.side', 'sell')" aria-pressed="{{ $lg['side'] === 'sell' ? 'true' : 'false' }}">Sell</button>
                            </div>
                            <button type="button" class="{{ $iconBtn }} ml-auto" wire:click="removeLeg({{ $i }})" aria-label="Remove leg {{ $i + 1 }}">✕</button>
                        </div>
                        <div class="mt-2 flex flex-wrap items-end gap-2">
                            <div class="flex min-w-0 flex-col gap-1">
                                <label for="lk-{{ $i }}" class="{{ $lbl }}">type</label>
                                <select id="lk-{{ $i }}" wire:model.live="{{ $base }}.kind" class="{{ $field }} pr-8">
                                    @foreach ($kinds as $k => $name)<option value="{{ $k }}">{{ $name }}</option>@endforeach
                                </select>
                            </div>
                            <div class="flex w-16 flex-col gap-1">
                                <label for="ll-{{ $i }}" class="{{ $lbl }}">lots</label>
                                <input id="ll-{{ $i }}" type="number" min="1" max="100" wire:model.live.debounce.400ms="{{ $base }}.lots" class="{{ $field }}">
                            </div>
                            <div class="flex min-w-0 flex-col gap-1">
                                <label for="le-{{ $i }}" class="{{ $lbl }}">expiry</label>
                                <select id="le-{{ $i }}" wire:model.live="{{ $base }}.expiry.rule" class="{{ $field }} pr-8">
                                    @foreach ($expiryRules as $r)@if (in_array($r['id'], $optionsUnderlying['expiry_kinds'], true))<option value="{{ $r['id'] }}">{{ $r['name'] }}</option>@endif @endforeach
                                </select>
                            </div>
                            @if ($er)
                                <div class="flex min-w-0 flex-col gap-1">
                                    <label for="len-{{ $i }}" class="{{ $lbl }}">which one</label>
                                    <select id="len-{{ $i }}" wire:model.live="{{ $base }}.expiry.n" class="{{ $field }} pr-8">
                                        @foreach ($er['words'] as $n => $w)<option value="{{ $n }}">{{ $w }}</option>@endforeach
                                    </select>
                                </div>
                            @endif
                        </div>
                        @if (($lg['kind'] ?? '') !== 'FUT')
                            <div class="mt-2 flex flex-wrap items-end gap-2">
                                <div class="flex min-w-0 flex-col gap-1">
                                    <label for="ls-{{ $i }}" class="{{ $lbl }}">strike</label>
                                    <select id="ls-{{ $i }}" wire:model.live="{{ $base }}.strike.rule" class="{{ $field }} pr-8">
                                        @foreach ($strikeRules as $r)@if ($r['id'] !== 'from_leg' || $i > 0)<option value="{{ $r['id'] }}">{{ $r['name'] }}</option>@endif @endforeach
                                    </select>
                                </div>
                                @foreach (array_filter([$sr['param'] ?? null, $sr['extra'] ?? null]) as $spec)
                                    <div class="flex w-24 flex-col gap-1">
                                        <label for="lp-{{ $i }}-{{ $spec['key'] }}" class="{{ $lbl }}">{{ ['n' => 'strikes away', 'pct' => '% away', 'inr' => 'premium ₹', 'delta' => 'delta', 'multiple' => 'round to', 'points' => 'points away', 'leg' => 'from leg'][$spec['key']] ?? $spec['key'] }}</label>
                                        <input id="lp-{{ $i }}-{{ $spec['key'] }}" type="number" min="{{ $spec['min'] }}" max="{{ $spec['max'] }}" step="{{ $spec['type'] === 'int' ? 1 : 'any' }}" wire:model.live.debounce.400ms="{{ $base }}.strike.{{ $spec['key'] }}" class="{{ $field }}">
                                    </div>
                                @endforeach
                            </div>
                        @endif
                        <p class="mt-2 text-xs text-slate-500">{{ ucfirst(\App\Domain\StrategyCompiler\Blocks\OptionCatalog::legWords($lg)) }}</p>
                    </div>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-2">
                @if (count($legs) < \App\Domain\StrategyCompiler\Blocks\OptionCatalog::MAX_LEGS)
                    <button type="button" class="{{ $btn }}" wire:click="addLeg">+ Add a leg</button>
                    <button type="button" class="{{ $btn }}" x-on:click="$dispatch('builder-chain-open')">Pick from the chain</button>
                @endif
            </div>

            <div class="space-y-2 border-t border-slate-100 pt-3">
                <p class="{{ $lbl }}">Close the whole position early when…</p>
                @foreach ($pos['exits'] ?? [] as $j => $x)
                    <div class="flex flex-wrap items-end gap-2" wire:key="pexit-{{ $j }}">
                        <label for="px-{{ $j }}" class="pb-2 text-sm text-slate-700">{{ $exitNames[$x['kind']] ?? $x['kind'] }}</label>
                        <input id="px-{{ $j }}" type="number" min="0" step="any" wire:model.live.debounce.400ms="ir.position.exits.{{ $j }}.value" class="{{ $field }} w-28">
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
