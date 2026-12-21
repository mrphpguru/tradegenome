@php
    $card = 'overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm';
    $head = 'flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/50 px-5 py-3';
    $btn = 'inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50';
    $btnMain = 'inline-flex min-h-9 items-center rounded-xl bg-primary-600 px-3 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-primary-700';
    $iconBtn = 'inline-flex h-9 w-9 items-center justify-center rounded-xl border border-slate-200 bg-white text-sm text-slate-600 transition hover:bg-slate-50 disabled:opacity-40';
    $input = 'min-h-9 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500';
    $lbl = 'text-xs text-slate-500';
    $draftPill = ['pending' => 'bg-amber-50 text-amber-800', 'needs_person' => 'bg-rose-50 text-rose-700', 'approved' => 'bg-emerald-50 text-emerald-700', 'rejected' => 'bg-slate-100 text-slate-700'];
    $setup = $ir['setup'] ?? [];
    $all = count($setup);
    $dirSteps = collect($setup)->filter(fn ($st) => in_array('direction', $blocks[$st['block']]['outputs'] ?? [], true));
    $shown = fn (string $block, string $p, array $params) => ! in_array($p, (\App\Domain\StrategyCompiler\Blocks\IrValidator::CONDITIONAL[$block][1] ?? []), true)
        || \App\Domain\StrategyCompiler\Blocks\IrValidator::needed($block, $params) === $p;
    $optsFor = fn (array $s, int $before, bool $whole) => in_array($s['type'], ['ref', 'level'], true) ? $refs($before, $s['needs'] ?? [], $whole) : [];
    $decided = $draft && in_array($draft->status->value, ['approved', 'rejected'], true);
    $originTag = ['video' => 'bg-emerald-50 text-emerald-700', 'choice' => 'bg-amber-50 text-amber-800', 'ours' => 'bg-amber-50 text-amber-800', 'changed' => 'bg-sky-50 text-sky-800', 'added' => 'bg-amber-50 text-amber-800'];
@endphp

<div class="space-y-6" x-data="{ tab: '{{ $checks !== [] && $draft ? 'chart' : 'rules' }}' }">
    {{-- the option cockpit's drawing: loaded with the page (both screens), as BuilderPayoff appears only once legs exist --}}
    @vite('resources/js/builder-payoff.js')

    @if ($stage === 'market')
        @include('livewire.admin.partials.builder-market')
    @elseif ($stage === 'trade')
        {{-- one view per market (owner 20 Dec 2026): partials/markets/<pack>.blade.php, same engine and libraries --}}
        @include('livewire.admin.partials.markets.'.(($here['pack']['id'] ?? 'nse') === 'mcx' ? 'mcx' : 'nse'))
    @else
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">{{ $draft ? 'Strategies' : (\App\Livewire\Admin\StrategyBuilder::tradeOf($ir) ? 'Step 3 of 3 · When to open and close it' : 'Step 2 of 2 · The rule') }}</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">{{ $draft ? 'Change a rule' : 'Build a strategy' }}</h1>
        </div>
        @if ($draft)
            <span class="inline-flex items-center gap-1.5 text-xs text-slate-500">
                Draft #{{ $draft->id }}
                <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $draftPill[$draft->status->value] }}">{{ $draft->status->label() }}</span>
                @if ($decided) · saving makes a new draft; this one stays as it is @endif
            </span>
        @endif
    </div>

    @if (($here['pack']['id'] ?? null) === 'crypto' && ! $draft)
        @include('livewire.admin.partials.markets.crypto')
    @endif

    {{-- the market this rule is built for (the first screen); changing it goes back there --}}
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm shadow-sm">
        <span class="text-slate-500">Market</span>
        <span class="font-semibold text-slate-900">{{ $here ? $here['pack']['name'].' · '.$here['asset']['name'] : strtoupper($ir['market'] ?? '') }}</span>
        <span class="text-slate-400" aria-hidden="true">·</span>
        <span class="text-slate-700">{{ ['options' => 'Options', 'hybrid' => 'Hybrid (future + options)'][\App\Livewire\Admin\StrategyBuilder::tradeOf($ir)] ?? ($here && in_array('perpetual', $here['asset']['trades'], true) ? 'Perpetual futures' : 'Futures') }}</span>
        <span class="text-slate-400" aria-hidden="true">·</span>
        <span class="font-mono text-slate-700">{{ strtoupper($ir['tf'] ?? '') }}</span>
        <button type="button" class="{{ $btn }} ml-auto" wire:click="changeMarket"
            @if (($ir['position']['instrument'] ?? null) === 'options') wire:confirm="If you pick another market, the option legs start again. Your steps stay." @endif>Change market</button>
    </div>

    @if ($draft)
        <livewire:admin.builder-verdict :draft-id="$draft->id" :key="'verdict-'.$draft->id" />
    @endif

    {{-- Phone: one column at a time --}}
    <div class="sticky top-0 z-20 -mx-1 bg-slate-50/95 px-1 py-2 lg:hidden">
        <div class="tg-bseg tg-bfull w-full" role="group" aria-label="Show">
            <button type="button" x-on:click="tab = 'rules'" :aria-pressed="tab === 'rules'">Rules</button>
            <button type="button" x-on:click="tab = 'chart'; $nextTick(() => document.getElementById('words-h')?.scrollIntoView({ block: 'start' }))" :aria-pressed="tab === 'chart'">Picture &amp; chart</button>
        </div>
    </div>


    {{-- Market and time --}}
    <section class="{{ $card }}" aria-labelledby="mk-h" :class="tab === 'chart' && 'max-lg:hidden'">
        <div class="{{ $head }}"><h2 id="mk-h" class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Market and time</h2></div>
        <div class="flex flex-wrap items-end gap-4 px-5 py-4">
            <div class="flex min-w-0 grow flex-col gap-1 sm:grow-0">
                <label for="f-name" class="{{ $lbl }}">Name</label>
                <input id="f-name" type="text" wire:model.live.blur="ir.name" maxlength="80" placeholder="e.g. Traffic light breakout" class="{{ $input }} w-full sm:w-72">
            </div>
            <div class="flex flex-col gap-1">
                <span class="{{ $lbl }}">Market</span>
                <button type="button" class="{{ $btn }}" wire:click="changeMarket">{{ $here['asset']['name'] ?? strtoupper($ir['market'] ?? '') }} · change</button>
            </div>
            <div class="flex flex-col gap-1">
                <label for="f-tf" class="{{ $lbl }}">Chart</label>
                <select id="f-tf" wire:model.live="ir.tf" class="{{ $input }} pr-8">
                    @foreach ($timeframes as $tf)<option value="{{ $tf }}">{{ strtoupper($tf) }}</option>@endforeach
                </select>
            </div>
            <div class="flex flex-col gap-1">
                <label for="f-tz" class="{{ $lbl }}">Times in</label>
                <select id="f-tz" wire:model.live="ir.tz" class="{{ $input }} pr-8">
                    @foreach ($zones as $z => $zl)<option value="{{ $z }}">{{ $zl }}</option>@endforeach
                    @unless (isset($zones[$ir['tz'] ?? '']))<option value="{{ $ir['tz'] }}">{{ $ir['tz'] }}</option>@endunless
                </select>
            </div>
            <div class="flex flex-col gap-1">
                <label for="f-max" class="{{ $lbl }}">Trades a day, at most</label>
                <input id="f-max" type="number" min="1" max="20" wire:model.live.blur="ir.max_trades_per_day" class="{{ $input }} w-24 font-mono tabular-nums">
            </div>
            <div class="flex flex-col gap-1">
                <span class="{{ $lbl }}" id="days-l">Days</span>
                <div class="flex flex-wrap gap-1" role="group" aria-labelledby="days-l">
                    @foreach ($days as $dname)
                        <label class="inline-flex min-h-9 items-center gap-1 rounded-xl border border-slate-200 bg-white px-2 text-sm text-slate-700">
                            <input type="checkbox" value="{{ $dname }}" wire:model.live="ir.days" class="tg-check">{{ ucfirst($dname) }}
                        </label>
                    @endforeach
                </div>
            </div>
            <div class="flex flex-col gap-1">
                <label for="f-side" class="{{ $lbl }}">Trades</label>
                <select id="f-side" wire:model.live="ir.side" class="{{ $input }} pr-8">
                    <option value="both">Buys and sells</option>
                    <option value="long">Buys only</option>
                    <option value="short">Sells only</option>
                </select>
            </div>
            <div class="flex flex-col gap-1">
                <label for="f-dl-max" class="{{ $lbl }}">Stop for the day after, losses</label>
                <input id="f-dl-max" type="number" min="1" max="20" placeholder="—" wire:model.live.blur="ir.day_limits.max_losses" class="{{ $input }} w-24 font-mono tabular-nums">
            </div>
            <div class="flex flex-col gap-1">
                <label for="f-dl-row" class="{{ $lbl }}">…or after, losses in a row</label>
                <input id="f-dl-row" type="number" min="1" max="20" placeholder="—" wire:model.live.blur="ir.day_limits.max_consecutive_losses" class="{{ $input }} w-24 font-mono tabular-nums">
            </div>
            <div class="flex flex-col gap-1">
                <span class="{{ $lbl }}" id="dl-sw">After N losses, switch the chart to</span>
                <div class="flex gap-1.5" role="group" aria-labelledby="dl-sw">
                    <label for="f-dl-n" class="sr-only">Losses before the switch</label>
                    <input id="f-dl-n" type="number" min="1" max="20" placeholder="N" wire:model.live.blur="ir.day_limits.after_losses.count" class="{{ $input }} w-20 font-mono tabular-nums">
                    <label for="f-dl-tf" class="sr-only">Chart after the switch</label>
                    <select id="f-dl-tf" wire:model.live="ir.day_limits.after_losses.tf" class="{{ $input }} pr-8">
                        <option value="">—</option>
                        @foreach ($timeframes as $tf)<option value="{{ $tf }}">{{ strtoupper($tf) }}</option>@endforeach
                    </select>
                </div>
            </div>
            @if (($ir['side'] ?? 'both') === 'both')
                <div class="flex flex-col gap-1">
                    <label for="f-dir" class="{{ $lbl }}">Buy or sell decided by</label>
                    <select id="f-dir" wire:model.live="ir.direction_from" class="{{ $input }} pr-8">
                        <option value="">Pick a step…</option>
                        @foreach ($dirSteps as $n => $st)<option value="{{ $st['id'] }}">Step {{ $n + 1 }} · {{ $blocks[$st['block']]['label'] }}</option>@endforeach
                    </select>
                </div>
            @endif
        </div>
    </section>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] 2xl:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]">
        <div class="min-w-0 space-y-6" :class="tab === 'chart' && 'max-lg:hidden'">
            {{-- Steps --}}
            <section class="{{ $card }}" aria-labelledby="steps-h">
                <div class="{{ $head }}">
                    <h2 id="steps-h" class="text-sm font-semibold text-slate-900">When should the trade start?</h2>
                </div>
                {{-- the trigger as a short story (Step 3 plan, owner 21 Dec 2026: "every trade is a story") --}}
                @if ($trigger)
                    <dl class="mx-5 mt-4 space-y-1.5 rounded-xl bg-slate-50 p-3 text-sm" aria-label="The start in plain words">
                        <div class="flex gap-2"><dt class="w-16 shrink-0 font-semibold text-slate-900">Start</dt><dd class="min-w-0 text-slate-700">{{ $trigger['start'] !== '' ? \Illuminate\Support\Str::after($trigger['start'], 'Start when ') : 'Add what fires the trade below.' }}</dd></div>
                        @if ($trigger['only_if'] !== '')
                            <div class="flex gap-2"><dt class="w-16 shrink-0 font-semibold text-slate-900">Only if</dt><dd class="min-w-0 text-slate-700">{{ \Illuminate\Support\Str::after($trigger['only_if'], 'Only if ') }}</dd></div>
                        @endif
                        <div class="flex gap-2"><dt class="w-16 shrink-0 font-semibold text-slate-900">On</dt><dd class="min-w-0 text-slate-700">{{ \Illuminate\Support\Str::after($trigger['guard'], 'On ') }}</dd></div>
                    </dl>
                @endif
                <div class="flex flex-wrap items-baseline justify-between gap-2 px-5 pt-4">
                    <h3 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">1 · Start: what fires the trade</h3>
                    <span class="text-xs text-slate-500">steps in order; each waits for the one before</span>
                </div>
                <ol class="divide-y divide-slate-100">
                    @forelse ($setup as $i => $st)
                        @php $def = $blocks[$st['block']] ?? null; @endphp
                        <li class="space-y-3 px-5 py-4" wire:key="step-{{ $st['id'] }}">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-sm font-semibold text-slate-900">{{ $i + 1 }} · {{ $def['label'] ?? $st['block'] }}</p>
                                <div class="flex gap-1.5">
                                    <button type="button" class="{{ $btn }}" x-on:click="tab = 'chart'; $dispatch('builder-step', { i: {{ $i }} }); $nextTick(() => document.getElementById('chart-h')?.scrollIntoView({ block: 'start', behavior: 'smooth' }))" title="Show where this step happens on the chart">Show on chart</button>
                                    <button type="button" class="{{ $iconBtn }}" wire:click="moveStep({{ $i }}, -1)" @disabled($i === 0) aria-label="Move step {{ $i + 1 }} up">↑</button>
                                    <button type="button" class="{{ $iconBtn }}" wire:click="moveStep({{ $i }}, 1)" @disabled($i === $all - 1) aria-label="Move step {{ $i + 1 }} down">↓</button>
                                    <button type="button" class="{{ $iconBtn }}" wire:click="removeStep({{ $i }})" wire:confirm="Remove step {{ $i + 1 }}?" aria-label="Remove step {{ $i + 1 }}">✕</button>
                                </div>
                            </div>
                            @if ($def)
                                @php $optional = ! ($def['needs_window'] ?? false) && $def['kind'] === 'event'; @endphp
                                @if (($def['needs_window'] ?? false) || $optional)
                                    <div class="flex flex-wrap items-end gap-3">
                                        @php
                                            $on = fn (bool $x) => ['min-h-9 px-3', 'bg-primary-600 text-white' => $x, 'bg-white text-slate-700' => ! $x];
                                            $isSession = isset($st['window']['session']);
                                            $isTimes = isset($st['window']) && ! $isSession;
                                        @endphp
                                        <div class="flex flex-col gap-1">
                                            <span class="{{ $lbl }}">When</span>
                                            <div class="inline-flex max-w-full flex-wrap overflow-hidden rounded-xl border border-slate-200 text-sm">
                                                <button type="button" wire:click="timing({{ $i }}, 'session')" @class($on($isSession))>A session</button>
                                                <button type="button" wire:click="timing({{ $i }}, 'window')" @class($on($isTimes))>Clock times</button>
                                                @if ($def['kind'] === 'event' && $i > 0)
                                                    <button type="button" wire:click="timing({{ $i }}, 'within')" @class($on(isset($st['within_bars'])))>Within N candles</button>
                                                    @if ($optional)
                                                        <button type="button" wire:click="timing({{ $i }}, 'before')" @class($on(! isset($st['window']) && ! isset($st['within_bars'])))>On step {{ $i }}'s candle</button>
                                                    @endif
                                                @endif
                                            </div>
                                        </div>
                                        @if (isset($st['within_bars']))
                                            <div class="flex flex-col gap-1">
                                                <label for="f-wb-{{ $i }}" class="{{ $lbl }}">within, candles of step {{ $i }}</label>
                                                <input id="f-wb-{{ $i }}" type="number" min="1" max="500" wire:model.live.blur="ir.setup.{{ $i }}.within_bars" class="{{ $input }} w-24 font-mono tabular-nums">
                                            </div>
                                        @elseif ($isSession)
                                            @php $named = collect($sessions)->firstWhere('id', $st['window']['session']); @endphp
                                            <div class="flex min-w-0 max-w-full flex-col gap-1">
                                                <label for="f-ws-{{ $i }}" class="{{ $lbl }}">session (from the global session list)</label>
                                                <select id="f-ws-{{ $i }}" wire:model.live="ir.setup.{{ $i }}.window.session" class="{{ $input }} max-w-full pr-8">
                                                    @unless ($named)<option value="{{ $st['window']['session'] }}">{{ $st['window']['session'] }} (not a session of this market)</option>@endunless
                                                    @foreach ($sessions as $ses)<option value="{{ $ses['id'] }}">{{ $ses['name'] }}</option>@endforeach
                                                </select>
                                            </div>
                                            @if (isset($named['minutes']))
                                                <div class="flex flex-col gap-1">
                                                    <label for="f-wm-{{ $i }}" class="{{ $lbl }}">length, minutes</label>
                                                    <input id="f-wm-{{ $i }}" type="number" min="5" max="600" placeholder="{{ $named['minutes'] }}" wire:model.live.blur="ir.setup.{{ $i }}.window.minutes" class="{{ $input }} w-24 font-mono tabular-nums">
                                                </div>
                                            @endif
                                            @if ($named)
                                                <p class="w-full text-xs text-slate-500">{{ \App\Domain\MarketData\Sessions\SessionCatalog::words($st['window'], $ir['tz'] ?? 'UTC') }} · follows each city's own clock (summer time included)</p>
                                            @endif
                                        @elseif ($optional && ! isset($st['window']) && $i > 0)
                                            <p class="pb-2 text-sm text-slate-500">Checked on the candle that finishes step {{ $i }}.</p>
                                        @else
                                            <div class="flex flex-col gap-1">
                                                <label for="f-wf-{{ $i }}" class="{{ $lbl }}">from</label>
                                                <input id="f-wf-{{ $i }}" type="time" wire:model.live.blur="ir.setup.{{ $i }}.window.from" class="{{ $input }} w-32">
                                            </div>
                                            <div class="flex flex-col gap-1">
                                                <label for="f-wt-{{ $i }}" class="{{ $lbl }}">to</label>
                                                <input id="f-wt-{{ $i }}" type="time" wire:model.live.blur="ir.setup.{{ $i }}.window.to" class="{{ $input }} w-32">
                                            </div>
                                        @endif
                                    </div>
                                @endif
                                <div class="flex flex-wrap items-end gap-3">
                                    @foreach ($def['params'] as $p => $s)
                                        @include('livewire.admin.partials.builder-param', ['path' => "ir.setup.$i.params.$p", 'opts' => $optsFor($s, $i, true)])
                                    @endforeach
                                </div>
                            @endif
                        </li>
                    @empty
                        <li class="px-5 py-6 text-sm text-slate-500">No steps yet. Add the first one below, or start from the example.</li>
                    @endforelse
                </ol>
                @if ($all < 8)
                    <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 px-5 py-3">
                        <span class="text-sm text-slate-600">+ Add a step:</span>
                        @foreach ($setupBlocks as $name => $b)
                            <button type="button" class="{{ $btn }}" wire:click="addStep('{{ $name }}')">{{ $b['label'] }}</button>
                        @endforeach
                    </div>
                @endif

                {{-- 2 · Only if: checks that must all be true when the start fires (each on its own chart) --}}
                @php $checksIr = $ir['only_if'] ?? []; @endphp
                <div class="border-t border-slate-100 px-5 pt-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">2 · Only if (optional)</h3>
                        <span class="text-xs text-slate-500">all must be true at the start; if not, it waits for the next start</span>
                    </div>
                    <ul class="mt-2 divide-y divide-slate-100">
                        @foreach ($checksIr as $k => $b)
                            @php $def = $blocks[$b['block']] ?? null; @endphp
                            <li class="flex flex-wrap items-end gap-3 py-3" wire:key="check-{{ $k }}-{{ $b['block'] }}">
                                <p class="w-full text-sm font-semibold text-slate-900">Only if · {{ $def['label'] ?? $b['block'] }}</p>
                                @foreach ($def['params'] ?? [] as $p => $s)
                                    @include('livewire.admin.partials.builder-param', ['path' => "ir.only_if.$k.params.$p", 'opts' => []])
                                @endforeach
                                <button type="button" class="{{ $iconBtn }}" wire:click="removeCheck({{ $k }})" aria-label="Remove this check">✕</button>
                            </li>
                        @endforeach
                    </ul>
                    @if (count($checksIr) < 6)
                        <div class="flex flex-wrap items-center gap-2 py-3">
                            <span class="text-sm text-slate-600">+ Only if:</span>
                            @foreach ($checkBlocks as $name => $b)
                                <button type="button" class="{{ $btn }}" wire:click="addCheck('{{ $name }}')">{{ $b['label'] }}</button>
                            @endforeach
                            @if ($optionsUnderlying)
                                <span class="inline-flex min-h-9 items-center rounded-xl border border-dashed border-slate-200 px-3 text-sm text-slate-400" title="India VIX is not collected yet; it comes once the feed stores it">India VIX · coming</span>
                            @endif
                        </div>
                    @endif
                </div>

                {{-- 3 · Guard rails: the days, trades a day and loss limits (set under Market and time) --}}
                <div class="border-t border-slate-100 px-5 py-4">
                    <h3 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">3 · Guard rails</h3>
                    <p class="mt-1 text-sm text-slate-600">Days, trades a day and the loss limits are set under <a href="#mk-h" class="underline decoration-dotted underline-offset-4">Market and time</a>.</p>
                </div>
            </section>

            {{-- What you trade: the chart or option legs (multi-leg plan M2, mockup 119) --}}
            @if ($optionsUnderlying)
                @include('livewire.admin.partials.builder-position')
            @endif

            {{-- Trade --}}
            <section class="{{ $card }}" aria-labelledby="trade-h">
                <div class="{{ $head }}"><h2 id="trade-h" class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Trade</h2></div>
                <div class="divide-y divide-slate-100">
                    @foreach (['entry' => 'Entry', 'stop' => 'Stop', 'target' => 'Target'] as $part => $title)
                        @php $b = $ir[$part]; $def = $blocks[$b['block']]; @endphp
                        <div class="flex flex-wrap items-end gap-3 px-5 py-4">
                            <p class="w-16 shrink-0 pb-2 text-sm font-semibold text-slate-900">{{ $title }}</p>
                            @foreach ($def['params'] as $p => $s)
                                @if ($shown($b['block'], $p, $b['params'] ?? []))
                                    @include('livewire.admin.partials.builder-param', ['path' => "ir.$part.params.$p", 'opts' => $optsFor($s, $all, false)])
                                @endif
                            @endforeach
                        </div>
                    @endforeach
                    @foreach (['manage' => 'Manage', 'exit' => 'Exit'] as $part => $title)
                        @foreach ($ir[$part] ?? [] as $k => $b)
                            @php $def = $blocks[$b['block']]; @endphp
                            <div class="flex flex-wrap items-end gap-3 px-5 py-4" wire:key="{{ $part }}-{{ $k }}">
                                <p class="w-16 shrink-0 pb-2 text-sm font-semibold text-slate-900">{{ $title }}</p>
                                @foreach ($def['params'] as $p => $s)
                                    @if ($shown($b['block'], $p, $b['params'] ?? []))
                                        @include('livewire.admin.partials.builder-param', ['path' => "ir.$part.$k.params.$p", 'opts' => $optsFor($s, $all, false)])
                                    @endif
                                @endforeach
                                <button type="button" class="{{ $iconBtn }}" wire:click="removePart('{{ $part }}', {{ $k }})" aria-label="Remove this {{ strtolower($title) }} rule">✕</button>
                            </div>
                        @endforeach
                    @endforeach
                    <div class="flex flex-wrap gap-2 px-5 py-3">
                        @if (count($ir['manage'] ?? []) < 4)<button type="button" class="{{ $btn }}" wire:click="addPart('manage')">+ Manage the open trade</button>@endif
                        @if (count($ir['exit'] ?? []) < 2)<button type="button" class="{{ $btn }}" wire:click="addPart('exit')">+ Exit at a time</button>@endif
                    </div>
                </div>
            </section>
        </div>

        {{-- Plain words and checks --}}
        <aside class="min-w-0 space-y-6 lg:sticky lg:top-4 lg:self-start">
            {{-- The rule as a picture, its checks with fixes, and its plain words (mockup 118) --}}
            <section class="{{ $card }}" aria-labelledby="words-h">
                <div class="{{ $head }}">
                    <h2 id="words-h" class="text-sm font-semibold text-slate-900">What the rule does</h2>
                    @if ($checks === [])
                        <span class="inline-flex items-center rounded-md bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">Ready to test</span>
                    @else
                        <span class="inline-flex items-center rounded-md bg-rose-50 px-2 py-0.5 text-xs font-medium text-rose-700">{{ count($checks) }} to fix</span>
                    @endif
                </div>
                <div class="space-y-4 px-5 py-4">
                    @if ($pic)@include('livewire.admin.partials.rule-picture', ['pic' => $pic])@endif
                    @if ($checks !== [])
                        <div class="space-y-2 rounded-xl bg-rose-50 p-3" role="status">
                            <p class="text-sm font-medium text-slate-900">{{ count($checks) === 1 ? '1 thing' : count($checks).' things' }} to fix before it can be tested. Tap one to go to it.</p>
                            <ul class="space-y-2">
                                @foreach ($checks as $k => $c)
                                    <li class="flex flex-wrap items-center gap-2">
                                        <button type="button" class="min-w-0 grow basis-48 text-left text-sm text-slate-700 underline decoration-dotted underline-offset-4 hover:text-slate-900"
                                                @if ($c['field']) x-on:click="tab = 'rules'; $nextTick(() => { const e = document.getElementById('{{ $c['field'] }}'); if (e) { e.scrollIntoView({ block: 'center', behavior: 'smooth' }); e.classList.add('tg-flash'); setTimeout(() => e.classList.remove('tg-flash'), 2400); } })" @endif>✗ {{ $c['text'] }}</button>
                                        @if ($c['fix'])
                                            <button type="button" class="{{ $btnMain }}" wire:click="fix({{ $k }})" title="{{ $c['fix']['label'] }}">Fix it for me</button>
                                            <span class="w-full text-xs text-slate-500">It will: {{ $c['fix']['label'] }}.</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <h3 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">In plain words</h3>
                    @if ($lines === [])
                        <p class="text-sm text-slate-500">The rule reads here once it has a step.</p>
                    @else
                        <dl class="space-y-2 text-sm">
                            @php $stepNo = 0; @endphp
                            @foreach ($lines as $l)
                                @php $o = $origins[$l['part'] === 'setup' ? 'setup'.($stepNo++) : $l['part']] ?? null; @endphp
                                <div>
                                    <dt class="flex flex-wrap items-center gap-2 font-medium text-slate-900">{{ $l['label'] }}
                                        @if ($o)
                                            @if ($o['kind'] === 'video')
                                                <a href="{{ $o['url'] }}" target="_blank" rel="noopener" class="rounded-md px-2 py-0.5 text-xs font-medium {{ $originTag['video'] }}">from the video {{ $o['at'] }} ↗</a>
                                            @else
                                                <span class="rounded-md px-2 py-0.5 text-xs font-medium {{ $originTag[$o['kind']] }}" @if (($o['note'] ?? '') !== '') title="{{ $o['note'] }}" @endif>{{ ['choice' => 'our choice: the video is vague', 'ours' => 'our choice: the video doesn\'t say', 'changed' => 'changed from the video\'s reading', 'added' => 'added for you: the AI left it out'][$o['kind']] }}</span>
                                            @endif
                                        @endif
                                    </dt>
                                    <dd class="text-slate-600">{{ $l['text'] }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                </div>
            </section>

            {{-- The legs priced on the newest stored chain: payoff, what-if sliders, Greeks, costs (multi-leg plan M2) --}}
            @if (($ir['position']['instrument'] ?? null) === 'options')
                <div :class="tab === 'rules' && 'max-lg:hidden'">
                    <livewire:admin.builder-payoff :ir="$ir" :key="'payoff-rule'" />
                </div>
            @endif

            {{-- The rule on the chart (SB-3 §4f): its own component, so its waiting never redraws this form --}}
            <div :class="tab === 'rules' && 'max-lg:hidden'">
                <livewire:admin.builder-chart :ir="$ir" />
            </div>

            <section class="{{ $card }}" aria-labelledby="miss-h">
                <div class="{{ $head }}"><h2 id="miss-h" class="text-sm font-semibold text-slate-900">Missing a piece?</h2></div>
                <div class="space-y-3 px-5 py-4">
                    @if ($draft && ($draft->not_fitting ?? []) !== [])
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-[0.12em] text-amber-700">Not in the builder yet</p>
                            <p class="mt-1 text-xs text-slate-500">Saving here tests the rule without these; they stay on the draft as a note “Tested without: …”.</p>
                            <ul class="mt-1 space-y-2">
                                @foreach ($draft->not_fitting as $k => $nf)
                                    <li class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                                        <span class="break-words">{{ $nf }}</span>
                                        <button type="button" class="mt-1.5 {{ $btn }}" wire:click="askLine('n', {{ $k }})">Ask for this piece</button>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    @if ($draft && ($draft->transcript ?? []) !== [])
                        <details>
                            <summary class="cursor-pointer text-sm font-medium text-slate-900">What the video says ({{ count($draft->transcript) }})</summary>
                            <ol class="mt-2 space-y-2">
                                @foreach ($draft->transcript as $k => $t)
                                    <li class="text-sm text-slate-700">
                                        <span class="font-mono text-xs tabular-nums text-slate-500">{{ $t['at'] ?? '' }}</span>
                                        <span class="break-words">{{ $t['text'] }}</span>
                                        <button type="button" class="ml-1 text-xs font-medium text-primary-700 hover:underline" wire:click="askLine('t', {{ $k }})">Ask for this piece</button>
                                    </li>
                                @endforeach
                            </ol>
                        </details>
                    @endif
                    <div class="space-y-1.5">
                        <label for="f-missing" class="{{ $lbl }}">Say in your words what the builder can't do yet</label>
                        <textarea id="f-missing" wire:model="missing" rows="2" placeholder="e.g. a red and a green candle side by side; their high and low are the range" class="{{ $input }} w-full"></textarea>
                        @error('missing')<p class="text-sm text-rose-600">{{ $message }}</p>@enderror
                        <button type="button" class="{{ $btn }}" wire:click="askPiece">Ask for this piece</button>
                    </div>
                    @if ($asked->isNotEmpty())
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Pieces asked for</p>
                            <ul class="mt-1 space-y-1.5 text-sm">
                                @foreach ($asked as $a)
                                    <li class="flex items-start justify-between gap-2">
                                        <span class="min-w-0 break-words text-slate-700">{{ \Illuminate\Support\Str::limit($a->text, 90) }}@if ($a->lab_rule_draft_id) <span class="text-xs text-slate-500">· draft #{{ $a->lab_rule_draft_id }}{{ $a->video_at ? ' at '.$a->video_at : '' }}</span>@endif</span>
                                        <span @class(['shrink-0 rounded-md px-2 py-0.5 text-xs font-medium', 'bg-emerald-50 text-emerald-700' => $a->status === 'added', 'bg-amber-50 text-amber-800' => $a->status !== 'added'])>{{ $a->status === 'added' ? 'Added' : 'Asked' }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </section>
            <div class="space-y-2">
                <button type="button" class="{{ $btnMain }} w-full justify-center" wire:click="save">{{ $draft && ! $decided ? 'Save changes to draft #'.$draft->id : 'Save as a new draft' }}</button>
                <p class="text-xs text-slate-500">A draft with checks to fix is kept as “Needs a person” until they are fixed. Nothing is tested until you approve it.</p>
            </div>
        </aside>
    </div>
    @endif
</div>
