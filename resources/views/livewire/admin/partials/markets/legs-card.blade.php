{{-- The legs card shared by the NSE and MCX views (owner 20 Dec 2026: a view per market, one engine and library
     underneath): templates of the chosen trade, the chain button, a future row for hybrid, compact legs. --}}
@php
    $trade = \App\Livewire\Admin\StrategyBuilder::tradeOf($ir) ?? 'options';
    $legs = $ir['position']['legs'] ?? [];
    $field = 'min-h-9 rounded-lg border border-slate-200 bg-white px-2 py-1 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500';
    $kinds = ['CE' => 'CE', 'PE' => 'PE', 'FUT' => 'FUT', 'signal' => 'With signal', 'signal_opposite' => 'Against signal', 'signal_future' => 'FUT with signal'];
    $expiries = [];
    foreach ($expiryRules as $r) {
        if (in_array($r['id'], $optionsUnderlying['expiry_kinds'] ?? [], true)) {
            foreach ($r['words'] as $n => $w) { $expiries[$r['id'].':'.$n] = ucfirst(str_replace(["'s expiry", 'the expiry in ', 'the next quarterly expiry after this month', 'the quarterly after that', 'the third quarterly'], ['', 'in ', 'next quarterly', 'quarterly after', 'third quarterly'], $w)); }
        }
    }
    $step = 'text-xs font-semibold uppercase tracking-[0.14em] text-slate-500';
@endphp
<section class="{{ $card }} lg:col-span-6" aria-labelledby="tr-h">
            <div class="{{ $head }}">
                <h2 id="tr-h" class="{{ $step }}">Legs</h2>
                <span class="text-xs text-slate-500">{{ count($legs) }} of {{ \App\Domain\StrategyCompiler\Blocks\OptionCatalog::MAX_LEGS }}</span>
            </div>
            <div class="space-y-4 px-4 py-4">
                <div class="flex flex-wrap gap-1.5" role="group" aria-label="Templates">
                    @foreach ($optionTemplates as $t)
                        @continue(($t['group'] ?? 'options') !== $trade)
                        <button type="button" class="tg-bpick" aria-pressed="{{ ($ir['position']['template'] ?? null) === $t['id'] ? 'true' : 'false' }}" wire:click="useTemplate('{{ $t['id'] }}')">{{ $t['name'] }}</button>
                    @endforeach
                </div>

                <div class="flex flex-wrap gap-2">
                    <button type="button" class="{{ $btnMain }}" x-on:click="$dispatch('builder-chain-open')">Open the option chain</button>
                    @if ($trade === 'hybrid')
                        <button type="button" class="{{ $btn }}" wire:click="addLeg('buy', 'FUT')">+ Buy future</button>
                        <button type="button" class="{{ $btn }}" wire:click="addLeg('sell', 'FUT')">− Sell future</button>
                    @endif
                </div>

                <ul class="space-y-2" aria-label="Legs">
                    @foreach ($legs as $i => $lg)
                        @php
                            $base = "ir.position.legs.$i";
                            $sr = collect($strikeRules)->firstWhere('id', $lg['strike']['rule'] ?? null);
                            $spec = $sr['param'] ?? null;
                            $isFut = in_array($lg['kind'] ?? '', \App\Domain\StrategyCompiler\Blocks\OptionCatalog::FUTURES, true);
                        @endphp
                        <li class="tg-tleg" wire:key="tleg-{{ $i }}-{{ count($legs) }}">
                            <button type="button" wire:click="flipLeg({{ $i }})" @class(['tg-bs', 'is-sell' => $lg['side'] === 'sell']) aria-label="Leg {{ $i + 1 }}: {{ $lg['side'] === 'buy' ? 'buy' : 'sell' }}, tap to switch">{{ $lg['side'] === 'buy' ? 'B' : 'S' }}</button>
                            <label class="sr-only" for="tk-{{ $i }}">Leg {{ $i + 1 }} type</label>
                            <select id="tk-{{ $i }}" wire:model.live="{{ $base }}.kind" class="{{ $field }} w-auto min-w-20 pr-7">
                                @foreach ($kinds as $k => $name)<option value="{{ $k }}">{{ $name }}</option>@endforeach
                            </select>
                            @if ($isFut)
                                <span class="text-sm text-slate-500">future</span>
                            @else
                                <label class="sr-only" for="ts-{{ $i }}">Leg {{ $i + 1 }} strike rule</label>
                                <select id="ts-{{ $i }}" wire:model.live="{{ $base }}.strike.rule" class="{{ $field }} w-28 pr-7">
                                    @foreach ($strikeRules as $r)@if ($r['id'] !== 'from_leg' || $i > 0)<option value="{{ $r['id'] }}">{{ ['atm' => 'ATM ±', 'pct' => '% away', 'premium' => 'Premium ₹', 'delta' => 'Delta', 'from_leg' => 'Pts from leg'][$r['id']] ?? $r['name'] }}</option>@endif @endforeach
                                </select>
                                @if ($spec)
                                    <label class="sr-only" for="tp-{{ $i }}">Leg {{ $i + 1 }} {{ $spec['key'] }}</label>
                                    <input id="tp-{{ $i }}" type="number" min="{{ $spec['min'] }}" max="{{ $spec['max'] }}" step="{{ $spec['type'] === 'int' ? 1 : 'any' }}" wire:model.live.debounce.400ms="{{ $base }}.strike.{{ $spec['key'] }}" class="{{ $field }} w-16 font-mono">
                                @endif
                            @endif
                            <label class="sr-only" for="te-{{ $i }}">Leg {{ $i + 1 }} expiry</label>
                            <select id="te-{{ $i }}" wire:change="legExpiry({{ $i }}, $event.target.value)" class="{{ $field }} w-32 pr-7">
                                @foreach ($expiries as $v => $w)<option value="{{ $v }}" @selected($v === ($lg['expiry']['rule'] ?? '').':'.($lg['expiry']['n'] ?? 0))>{{ $w }}</option>@endforeach
                            </select>
                            <span class="tg-lots" role="group" aria-label="Leg {{ $i + 1 }} lots">
                                <button type="button" wire:click="legLots({{ $i }}, -1)" aria-label="One lot fewer">−</button>
                                <span class="font-mono">{{ $lg['lots'] }}</span>
                                <button type="button" wire:click="legLots({{ $i }}, 1)" aria-label="One lot more">+</button>
                            </span>
                            <span class="tg-legpx font-mono" data-leg-px="{{ $i }}">…</span>
                            <button type="button" class="{{ $iconBtn }} ml-auto" wire:click="removeLeg({{ $i }})" aria-label="Remove leg {{ $i + 1 }}">✕</button>
                            <p class="w-full text-xs text-slate-500">{{ ucfirst(\App\Domain\StrategyCompiler\Blocks\OptionCatalog::legWords($lg)) }}</p>
                        </li>
                    @endforeach
                </ul>
                @if ($legs === [])
                    <p class="text-sm text-slate-500">Pick a template, or open the chain and tap B or S on a price.</p>
                @endif
                <p class="text-xs text-slate-500">Each strike is kept as a rule (ATM ± strikes, % away, premium, delta), not a fixed number, so the same legs work on any day in a test or on paper.</p>
            </div>
        </section>

