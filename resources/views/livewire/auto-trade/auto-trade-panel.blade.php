@php
    use App\Domain\AutoTrade\Services\AutoTradeChangeService;
    use App\Domain\AutoTrade\Support\RuleCatalog;
    $card = 'rounded-2xl border border-slate-200 bg-white';
    $acc = $effective['account'];
    $ist = static fn ($t) => $t?->setTimezone(AutoTradeChangeService::WAIT_TZ)->format('j M H:i');
    $waitText = $accountDefs['change_wait']['options'][$acc['change_wait']] ?? $acc['change_wait'];
    $groups = static fn (array $defs) => collect($defs)->reject(fn ($d) => ! empty($d['hidden']))->groupBy('group', true);
    $activeTab = in_array($tab, ['strategy', 'cell'], true) ? 'strategies' : $tab;
@endphp

<div class="space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Sentinel</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Auto trade</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">
                When Sentinel may open a trade, how it runs it, and your limits. One Default rule set; every strategy can follow it or have its own.
            </p>
        </div>
    </div>

    @php
        $tone = ['off' => ['border-slate-300 bg-slate-50', 'bg-slate-400', 'text-slate-900'],
                 'dry' => ['border-amber-300 bg-amber-50', 'bg-amber-500', 'text-amber-900'],
                 'live' => ['border-rose-300 bg-rose-50', 'bg-rose-600', 'text-rose-900'],
                 'stopped' => ['border-rose-400 bg-rose-50', 'bg-rose-600', 'text-rose-900']][$status['state']];
    @endphp
    <section class="rounded-2xl border-2 {{ $tone[0] }} p-5 sm:p-6" aria-labelledby="at-status" role="status">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
                <h2 id="at-status" class="flex items-center gap-3 text-xl font-semibold sm:text-2xl {{ $tone[2] }}">
                    <span class="inline-block h-3.5 w-3.5 shrink-0 rounded-full {{ $tone[1] }}" aria-hidden="true"></span>{{ $status['title'] }}
                </h2>
                <p class="mt-1.5 max-w-2xl text-sm text-slate-700 sm:text-base">{{ $status['line'] }}</p>
            </div>
            @if (in_array($status['state'], ['dry', 'live'], true))
                <button type="button" wire:click="stopNow" wire:confirm="Stop auto trading now? Master goes OFF at once and every waiting change is cancelled."
                        class="min-h-[2.75rem] shrink-0 rounded-xl bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-700">■ Stop auto trading now</button>
            @elseif ($status['state'] === 'off')
                <div class="flex shrink-0 flex-col gap-2 sm:items-end">
                    <button type="button" wire:click="startDry" wire:confirm="Start the dry run? Sentinel checks each signal and writes down the order it would send. It sends nothing by itself; a ▶ Place on the card sends only after your PIN."
                            class="min-h-[2.75rem] rounded-xl bg-amber-500 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-600">▶ Start dry run</button>
                    <p class="text-xs text-slate-600">Works at once. Sends nothing by itself.</p>
                    @if ($pending->isNotEmpty())
                        <button type="button" wire:click="stopNow" wire:confirm="Keep auto trading OFF? Every waiting change is cancelled."
                                class="min-h-[2.75rem] rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Cancel waiting changes</button>
                    @endif
                </div>
            @endif
        </div>
        <dl class="mt-4 grid gap-3 border-t border-slate-200/70 pt-4 sm:grid-cols-3">
            @foreach ($status['facts'] as [$k, $v])
                <div class="min-w-0">
                    <dt class="text-xs font-medium uppercase tracking-[0.12em] text-slate-500">{{ $k }}</dt>
                    <dd class="mt-0.5 text-sm text-slate-900">{{ $v }}</dd>
                </div>
            @endforeach
        </dl>
        @if ($status['warning'])
            <p class="mt-3 rounded-xl bg-white px-3 py-2 text-sm font-medium text-amber-800" role="alert">{{ $status['warning'] }}</p>
        @endif
    </section>

    <nav class="flex gap-2 overflow-x-auto pb-1" role="tablist" aria-label="Auto trade">
        @foreach (\App\Livewire\AutoTrade\AutoTradePanel::TABS as $key => $text)
            <button type="button" wire:click="show('{{ $key }}')" role="tab" aria-selected="{{ $activeTab === $key ? 'true' : 'false' }}"
                    class="shrink-0 rounded-xl px-3.5 py-2 text-sm font-medium transition {{ $activeTab === $key ? 'bg-primary-600 text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50' }}">
                {{ $text }}@if ($key === 'overview' && $pending->isNotEmpty()) · {{ $pending->count() }} waiting @endif
            </button>
        @endforeach
    </nav>

    @if (session('auto_trade_saved'))
        <p class="rounded-xl bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ session('auto_trade_saved') }}</p>
    @endif
    @if ($errors->any() && ! $errors->has('password'))
        <div class="rounded-xl bg-rose-50 px-4 py-2.5 text-sm text-rose-700" role="alert">
            <p class="font-medium">Not saved:</p>
            <ul class="mt-1 list-disc pl-5">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    {{-- OVERVIEW --}}
    @if ($tab === 'overview')
        @php
            $stop = $sentinel['stopped'] ?? null;
        @endphp
        <section class="{{ $card }} p-5 sm:p-6" aria-labelledby="ov-stop">
            <h2 id="ov-stop" class="text-sm font-semibold text-slate-900">How to stop and start</h2>
            <div class="mt-3 grid gap-4 md:grid-cols-2">
                <div>
                    <h3 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Stop at once (no password, no PIN)</h3>
                    <ul class="mt-2 space-y-1.5 text-sm text-slate-700">
                        <li><span class="font-medium">Phone:</span> send <code>/stop</code> to the trade bot. Master OFF, waiting changes cancelled, and a STOP on the T40 that holds even if this page is down.</li>
                        <li><span class="font-medium">Any browser</span> (phone lost): the red <span class="font-medium">■ Stop auto trading now</span> button in the status card at the top. It is there whenever auto trading is on (DRY or LIVE). Master OFF, waiting changes cancelled.</li>
                        <li><span class="font-medium">On the T40:</span> <code>python -m bots.tradegenome_sentinel.auto stop</code></li>
                    </ul>
                    <p class="mt-2 text-xs text-slate-500">A stolen phone can stop auto trading, never start it.</p>
                </div>
                <div>
                    <h3 class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Start again</h3>
                    <ol class="mt-2 list-decimal space-y-1.5 pl-5 text-sm text-slate-700">
                        @if ($stop)
                            <li>On the T40: <code>python -m bots.tradegenome_sentinel.auto start</code> (clears the STOP; only possible on the machine).</li>
                        @endif
                        <li>The <span class="font-medium">▶ Start dry run</span> button in the status card at the top (one tap, works at once, sends nothing by itself). LIVE (Limits &amp; changes → Master switch, with your password) is a riskier change: it takes effect {{ ['next_0600' => 'at the next 06:00 IST', '1h' => 'after 1 hour', 'now' => 'at once'][$acc['change_wait']] ?? $waitText }}{{ $acc['change_wait'] === 'now' ? '' : ' (Undo on Telegram meanwhile)' }}.</li>
                        <li><span class="font-medium">Strategies</span> → set a strategy · market · wallet to One-click (at once while OFF or DRY; waits once LIVE).</li>
                    </ol>
                </div>
            </div>
        </section>
        <div class="grid gap-4 lg:grid-cols-2">
            <section class="{{ $card }} p-5 sm:p-6" aria-labelledby="ov-wait">
                <h2 id="ov-wait" class="text-sm font-semibold text-slate-900">Waiting to take effect</h2>
                @forelse ($pending as $c)
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3 first-of-type:border-0 first-of-type:pt-0">
                        <div class="min-w-0 text-sm">
                            <p class="text-slate-900">{{ $label($c->scope, $c->key) }}: {{ $show($c->scope, $c->key, $c->old_value) }} → {{ $c->to_default ? 'Default ('.$show($c->scope, $c->key, $c->new_value).')' : $show($c->scope, $c->key, $c->new_value) }}</p>
                            <p class="text-xs text-slate-500">asked {{ $ist($c->requested_at) }} · takes effect {{ $ist($c->effective_at) }} IST</p>
                        </div>
                        <button type="button" wire:click="cancelChange({{ $c->id }})" class="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Cancel</button>
                    </div>
                @empty
                    <p class="mt-3 text-sm text-slate-500">Nothing waiting.</p>
                @endforelse
            </section>

            <section class="{{ $card }} p-5 sm:p-6" aria-labelledby="ov-modes">
                <h2 id="ov-modes" class="text-sm font-semibold text-slate-900">Automated now</h2>
                @php
                    $on = collect($effective['strategies'] + $effective['builder_rules'])->flatMap(fn ($s, $id) => collect($s['modes'])->flatMap(fn ($w, $m) => collect($w)->reject(fn ($mode) => $mode === 'off')->map(fn ($mode, $wallet) => $s['name'].' · '.$s['markets'][$m].' · '.$wallet.' — '.RuleCatalog::MODES[$mode]))->values());
                @endphp
                @forelse ($on as $line)
                    <p class="mt-2 text-sm text-slate-700">{{ $line }}</p>
                @empty
                    <p class="mt-3 text-sm text-slate-500">No strategy is automated. Alerts and the paper record run as always.</p>
                @endforelse
                <p class="mt-3 text-xs text-slate-500">Sentinel sends nothing by itself: a strategy set to One-click gets a ▶ Place button on its Telegram card, and only your PIN sends it (doc 99).</p>
            </section>

            <section class="{{ $card }} p-5 sm:p-6 lg:col-span-2" aria-labelledby="ov-always">
                <h2 id="ov-always" class="text-sm font-semibold text-slate-900">Always on (cannot be switched off)</h2>
                <ul class="mt-3 grid gap-1.5 text-sm text-slate-700 sm:grid-cols-2">
                    @foreach (RuleCatalog::ALWAYS_ON as $line)<li>✓ {{ $line }}</li>@endforeach
                </ul>
            </section>
        </div>
    @endif

    {{-- STRATEGIES: automation per strategy · market · wallet (owner 27 Nov 2026) --}}
    @if (in_array($tab, ['strategies', 'strategy', 'cell'], true))
        <section class="{{ $card }} p-5 sm:p-6" aria-labelledby="st-h">
            <h2 id="st-h" class="text-sm font-semibold text-slate-900">Automate a strategy</h2>
            <p class="mt-1 max-w-3xl text-sm text-slate-600">
                Switch on to let Sentinel place this strategy's trades in that wallet. <span class="font-medium">One-click</span>: you press Place and your PIN on each trade.
                <span class="font-medium">Auto</span>: placed with no question (locked until a strategy has earned it).
                Alerts and the paper record continue exactly as today, on or off.
            </p>
            @error('modes') <p class="mt-2 text-sm text-rose-600" role="alert">{{ $message }}</p> @enderror
            @forelse ($effective['strategies'] as $id => $s)
                <div class="mt-5 border-t border-slate-100 pt-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-medium text-slate-900">{{ $s['name'] }} @if ($s['timeframe'])<span class="text-sm font-normal text-slate-500">· {{ $s['timeframe'] }}</span>@endif</h3>
                        <button type="button" wire:click="show('strategy', '{{ $id }}')" class="rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                            Strategy rules · {{ collect($s['rules'])->where('own', true)->count() ?: 'all' }} {{ collect($s['rules'])->where('own', true)->count() ? 'own' : 'Default' }} {{ $tab === 'strategy' && $strategy === $id ? '▴' : '▾' }}
                        </button>
                    </div>
                    @if ($tab === 'strategy' && $strategy === $id)
                        @include('livewire.auto-trade.editor', ['what' => 'strategy', 'title' => $s['name'].' · rules for every market and wallet'])
                    @endif
                    @if ($s['markets'] === [])
                        <p class="mt-2 text-sm text-slate-500">Not live on any market.</p>
                    @endif
                    <div class="mt-3 grid gap-3 [grid-template-columns:repeat(auto-fill,minmax(min(100%,17rem),1fr))]">
                        @foreach ($s['markets'] as $market => $marketLabel)
                            <div class="rounded-xl border border-slate-200 p-3">
                                <p class="text-sm font-medium text-slate-900">{{ $marketLabel }}</p>
                                @foreach (RuleCatalog::WALLETS as $wallet)
                                    @php
                                        $mode = $modes[$id][$market][$wallet] ?? 'off';
                                        $on = $mode !== 'off';
                                        $whyW = $whyNot($id, $market, $wallet);
                                    @endphp
                                    <div class="mt-2 flex items-center justify-between gap-3 border-t border-slate-100 pt-2 first-of-type:border-0">
                                        <div class="min-w-0">
                                            <p class="text-sm text-slate-700">{{ $wallet }} wallet</p>
                                            <p class="text-xs {{ $on ? 'text-primary-700' : 'text-slate-500' }}">{{ $on ? 'Automated · '.RuleCatalog::MODES[$mode] : 'Not automated' }}</p>
                                        </div>
                                        <div class="flex items-center gap-2">
                                            @if ($on)
                                                <select wire:model.live="modes.{{ $id }}.{{ $market }}.{{ $wallet }}" aria-label="How: {{ $s['name'] }} {{ $marketLabel }} {{ $wallet }}"
                                                        class="rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 pr-8 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500">
                                                    <option value="one_click">One-click</option>
                                                    <option value="auto" disabled>Auto (locked)</option>
                                                </select>
                                            @endif
                                            <x-tg.switch :on="$on" :disabled="$whyW !== null && ! $on" label="Automate {{ $s['name'] }} {{ $marketLabel }} {{ $wallet }}"
                                                         wire:click="toggleAutomate('{{ $id }}', '{{ $market }}', '{{ $wallet }}')" />
                                        </div>
                                    </div>
                                    @php
                                        $cr = $s['cells'][$market][$wallet];
                                        $cur = $wallet === 'INR' ? '₹' : '$';
                                        $riskText = $cr['risk_by']['value'] === 'money' ? 'risk '.$cur.$cr['risk_money']['value'] : 'risk '.$cr['risk_pct']['value'].' % of wallet';
                                        $sizeText = match ($cr['size_method']['value']) {
                                            'fixed' => 'Fixed '.$cr['size_qty']['value'],
                                            'fixed_capped' => 'Fixed '.$cr['size_qty']['value'].', less when SL is far ('.$riskText.')',
                                            default => 'Quantity from the SL ('.$riskText.')',
                                        };
                                        $ownCount = collect($cr)->where('from', 'cell')->count();
                                    @endphp
                                    @if ($whyW && ! $on)
                                        <p class="mt-1 text-xs text-slate-500">Cannot be switched on: {{ $whyW }}.</p>
                                    @endif
                                    <div class="mt-1 flex flex-wrap items-center justify-between gap-2">
                                        <p class="min-w-0 text-xs text-slate-600">Size: {{ $sizeText }}{{ $ownCount ? ' · '.$ownCount.' own rule'.($ownCount === 1 ? '' : 's') : '' }}</p>
                                        <button type="button" wire:click="openCell('{{ $id }}', '{{ $market }}', '{{ $wallet }}')" aria-expanded="{{ $tab === 'cell' && $cell === RuleCatalog::modeKey($id, $market, $wallet) ? 'true' : 'false' }}"
                                                class="min-h-[2.25rem] text-xs font-medium text-primary-600 hover:underline">Rules &amp; size {{ $tab === 'cell' && $cell === RuleCatalog::modeKey($id, $market, $wallet) ? '▴' : '▾' }}</button>
                                    </div>
                                    @php
                                        $wait = $pending->first(fn ($c) => $c->scope === RuleCatalog::SCOPE_MODE && $c->key === RuleCatalog::modeKey($id, $market, $wallet));
                                    @endphp
                                    @if ($wait)
                                        <p class="mt-1 text-xs text-amber-700">Saved: {{ $wait->new_value === 'off' ? 'Off' : 'On · '.(RuleCatalog::MODES[$wait->new_value] ?? $wait->new_value) }} from {{ $ist($wait->effective_at) }} IST</p>
                                    @endif
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                    @php
                        [$ecs, $ecm, $ecw] = array_pad(explode('|', $cell), 3, '');
                    @endphp
                    @if ($tab === 'cell' && $ecs === $id && isset($s['markets'][$ecm]))
                        @include('livewire.auto-trade.editor', ['what' => 'cell', 'title' => $s['name'].' · '.$s['markets'][$ecm].' · '.$ecw.' wallet · rules & size'])
                    @endif
                </div>
            @empty
                <p class="mt-3 text-sm text-slate-500">No strategies: Sentinel's strategy registry was not found.</p>
            @endforelse
            <div class="mt-5 border-t border-slate-100 pt-4">
                <h3 class="font-medium text-slate-900">Your builder rules <span class="text-sm font-normal text-slate-500">· NSE and MCX</span></h3>
                <p class="mt-1 max-w-3xl text-sm text-slate-600">Every rule you send to paper shows here and gets a dry run. Your limits and the broker are in <button type="button" wire:click="show('limits')" class="font-medium text-primary-600 hover:underline">Limits &amp; changes</button>.</p>
                @if ($effective['builder_rules'] === [])
                    <p class="mt-2 text-sm text-slate-500">No NSE or MCX rule is on paper now. Open a rule in the builder and tap Send to paper trading.</p>
                @endif
                <div class="mt-3 grid gap-3 [grid-template-columns:repeat(auto-fill,minmax(min(100%,17rem),1fr))]">
                    @foreach ($effective['builder_rules'] as $id => $s)
                        @foreach ($s['markets'] as $market => $marketLabel)
                            @php
                                $on = ($modes[$id][$market]['INR'] ?? 'off') !== 'off';
                                $whyR = $whyNotRule($id, $market);
                                $wait = $pending->first(fn ($c) => $c->scope === RuleCatalog::SCOPE_MODE && $c->key === RuleCatalog::modeKey($id, $market, 'INR'));
                            @endphp
                            <div class="rounded-xl border border-slate-200 p-3" wire:key="{{ $id }}-{{ $market }}">
                                <div class="flex items-center justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="text-sm font-medium text-slate-900">{{ $s['name'] }}</p>
                                        <p class="text-xs {{ $on ? 'text-primary-700' : 'text-slate-500' }}">{{ $marketLabel }} · {{ $on ? 'Automated · One-click' : 'Not automated' }}</p>
                                    </div>
                                    <x-tg.switch :on="$on" :disabled="$whyR !== null && ! $on" label="Automate {{ $s['name'] }} {{ $marketLabel }}"
                                                 wire:click="toggleAutomate('{{ $id }}', '{{ $market }}', 'INR')" />
                                </div>
                                <p class="mt-1 text-xs text-slate-500">{{ $whyR && ! $on ? 'Cannot be switched on yet: '.$whyR.'.' : $s['paper_trades'][$market].' paper trades' }}</p>
                                @if ($wait)
                                    <p class="mt-1 text-xs text-amber-700">Saved: {{ $wait->new_value === 'off' ? 'Off' : 'On · One-click' }} from {{ $ist($wait->effective_at) }} IST</p>
                                @endif
                            </div>
                        @endforeach
                    @endforeach
                </div>
            </div>
            <p class="mt-4 text-xs text-slate-500">Switching on works at once while auto trading is OFF or in DRY RUN (nothing can be sent). Once LIVE (or LIVE is waiting) it is a riskier change and takes effect {{ ['next_0600' => 'at the next 06:00 IST', '1h' => 'after 1 hour', 'now' => 'at once'][$acc['change_wait']] ?? $waitText }}. Switching off always works at once.</p>
            @include('livewire.auto-trade.confirm', ['what' => 'modes'])
        </section>
    @endif

    {{-- DEFAULT RULES (a strategy's and a cell's rules open inline on the Strategies tab) --}}
    @if ($tab === 'default')
        @php
            $isCell = $tab === 'cell';
            $isStrategy = $tab === 'strategy' || $isCell;  // a level that inherits from the one above
            [$cs, $cm, $cw] = $isCell ? explode('|', $cell) : ['', '', ''];
            $defsHere = $isCell ? $sizeDefs + $ruleDefs : $ruleDefs;
            $inheritWord = $isCell ? 'Inherit' : 'Default';
        @endphp
        <section class="{{ $card }} p-5 sm:p-6" aria-labelledby="ru-h">
            @if ($isCell)
                <button type="button" wire:click="show('strategies')" class="text-sm font-medium text-primary-600 hover:underline">← All strategies</button>
                <h2 id="ru-h" class="mt-2 text-lg font-semibold text-slate-900">{{ $effective['strategies'][$cs]['name'] }} · {{ $effective['strategies'][$cs]['markets'][$cm] }} · {{ $cw }} wallet</h2>
                <p class="mt-1 text-sm text-slate-500">This strategy in this market and wallet. Each rule is inherited (the strategy's own, else Default) until you untick Inherit; then it is this one's own. Size: not set = risk-based with the risk per trade below.</p>
            @elseif ($isStrategy)
                <button type="button" wire:click="show('strategies')" class="text-sm font-medium text-primary-600 hover:underline">← All strategies</button>
                <h2 id="ru-h" class="mt-2 text-lg font-semibold text-slate-900">{{ $effective['strategies'][$strategy]['name'] }} · rules</h2>
                <p class="mt-1 text-sm text-slate-500">Each rule follows Default until you untick it; then it is this strategy's own.</p>
            @else
                <h2 id="ru-h" class="text-lg font-semibold text-slate-900">Default rules</h2>
                <p class="mt-1 text-sm text-slate-500">Used by every strategy, except where a strategy has its own rule. Hard blocks the trade · Soft warns (in Auto it blocks) · Off.</p>
            @endif

            @include('livewire.auto-trade.rules', ['fold' => false])
            @include('livewire.auto-trade.confirm', ['what' => $isCell ? 'cell' : ($isStrategy ? 'strategy' : 'default')])
        </section>
    @endif

    {{-- LIMITS & CHANGES --}}
    @if ($tab === 'limits')
        <section class="{{ $card }} p-5 sm:p-6" aria-labelledby="li-h">
            <h2 id="li-h" class="text-lg font-semibold text-slate-900">Limits &amp; changes</h2>
            <p class="mt-1 text-sm text-slate-500">Every limit is yours to set. The grey safety ceiling is built into the code and only stops a typing mistake or a bug. A strategy's own risk can never be above your limit.</p>
            @foreach ($groups($accountDefs) as $group => $defs)
                <h3 class="mt-6 text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">{{ $group }}</h3>
                @php
                    $missing = RuleCatalog::missing($group, $acc, $pending->where('scope', RuleCatalog::SCOPE_ACCOUNT)->mapWithKeys(fn ($c) => [$c->key => $c->new_value])->all());
                @endphp
                @if ($missing !== [])<p class="mt-2 rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900" role="note">No real order can go out on {{ $group }} yet, even when Real orders is On. Still to fill in: {{ implode(' · ', $missing) }}.</p>@endif
                @if (isset(RuleCatalog::GROUP_NOTES[$group]))<p class="mt-1 text-sm text-slate-500">{{ RuleCatalog::GROUP_NOTES[$group] }}</p>@endif
                @foreach ($defs as $key => $def)
                    <div class="mt-3 grid gap-2 border-t border-slate-100 pt-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center" wire:key="acc-{{ $key }}">
                        <div class="min-w-0">
                            <label for="f-{{ $key }}" class="text-sm text-slate-900">{{ $def['label'] }}</label>
                            @if (isset($def['ceiling']))<p class="text-xs text-slate-400">safety ceiling {{ $def['ceiling'] }}</p>@endif
                            @if (isset($def['help']))<p class="text-xs text-slate-500">{{ $def['help'] }}</p>@endif
                            @error('form.'.$key) <p class="text-sm text-rose-600" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div class="sm:justify-self-end">@include('livewire.auto-trade.field', ['key' => $key, 'def' => $def, 'disabled' => false])</div>
                    </div>
                @endforeach
            @endforeach
            <p class="mt-4 text-xs text-slate-500">
                Markets and wallets without a max quantity here ({{ collect($effective['strategies'])->flatMap(fn ($s) => $s['markets'])->unique()->flatMap(fn ($label, $m) => collect(RuleCatalog::WALLETS)->reject(fn ($w) => isset(RuleCatalog::QTY_CEILING[$m][$w]))->map(fn ($w) => $label.' '.$w))->implode(', ') ?: 'none' }})
                cannot be traded by Sentinel until their safety ceiling is agreed.
                A safer change works at once; a riskier one (more risk, a check loosened, LIVE, a shorter wait, a strategy switched on once LIVE) waits.
            </p>
            @include('livewire.auto-trade.confirm', ['what' => 'limits'])
        </section>
    @endif

    {{-- HISTORY --}}
    @if ($tab === 'history')
        <section class="{{ $card }} p-5 sm:p-6" aria-labelledby="hi-h">
            <h2 id="hi-h" class="text-sm font-semibold text-slate-900">Every change</h2>
            @forelse ($history as $c)
                <div class="mt-3 border-t border-slate-100 pt-3 text-sm first-of-type:border-0">
                    <p class="text-slate-900">{{ $label($c->scope, $c->key) }}: {{ $show($c->scope, $c->key, $c->old_value) }} → {{ $c->to_default ? 'Default' : $show($c->scope, $c->key, $c->new_value) }}</p>
                    <p class="text-xs text-slate-500">
                        {{ $ist($c->requested_at) }} IST · {{ $c->channel }} · {{ $c->direction }} ·
                        <span class="{{ $c->status === 'applied' ? 'text-emerald-700' : ($c->status === 'pending' ? 'text-amber-700' : 'text-slate-500') }}">{{ $c->status }}</span>
                        @if ($c->status === 'applied') {{ $ist($c->applied_at) }} @elseif ($c->status === 'pending') until {{ $ist($c->effective_at) }} @endif
                        @if ($c->note) · {{ $c->note }} @endif
                    </p>
                </div>
            @empty
                <p class="mt-3 text-sm text-slate-500">No changes yet: every setting is at its default.</p>
            @endforelse
        </section>
    @endif
</div>
