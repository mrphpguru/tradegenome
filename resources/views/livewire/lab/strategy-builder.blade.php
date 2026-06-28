<div class="mx-auto max-w-3xl space-y-5">

    {{-- shared operand suggestions for the right-hand side of any comparison (price/indicators/anchors) --}}
    <datalist id="tg-operands">
        @foreach ($operandList as $op)<option value="{{ $op }}"></option>@endforeach
    </datalist>

    {{-- back --}}
    <a href="{{ route('lab.home') }}" wire:navigate class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-slate-700">
        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 010 1.06L9.06 10l3.73 3.71a.75.75 0 11-1.06 1.06l-4.25-4.24a.75.75 0 010-1.06l4.25-4.24a.75.75 0 011.06 0z" clip-rule="evenodd"/></svg>
        Strategy Lab
    </a>

    <header class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-xl font-semibold text-slate-900">Build a strategy</h1>
            <p class="mt-1 text-sm text-slate-500">Stack the steps in the order they happen. No code — it saves as a process and backtests itself.</p>
        </div>
        <button type="button" wire:click="save" wire:loading.attr="disabled"
            class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 disabled:opacity-50">
            Save &amp; backtest →
        </button>
    </header>

    @if ($error)
        <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700">{{ $error }}</div>
    @endif

    {{-- templates --}}
    <div class="flex flex-wrap items-center gap-2 text-xs">
        <span class="text-slate-400">Start from:</span>
        <button type="button" wire:click="loadRejectionExample" class="rounded-full border border-slate-200 bg-white px-3 py-1 font-medium text-slate-600 hover:border-slate-300">EMA5 rejection short</button>
        <button type="button" wire:click="loadCrossoverExample" class="rounded-full border border-slate-200 bg-white px-3 py-1 font-medium text-slate-600 hover:border-slate-300">EMA crossover long</button>
    </div>

    {{-- context --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Context</h2>
        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label class="block"><span class="text-xs text-slate-500">Name</span>
                <input type="text" wire:model="name" class="mt-1 w-full rounded-lg border-slate-200 text-sm" placeholder="My strategy"></label>
            <label class="block"><span class="text-xs text-slate-500">Direction</span>
                <select wire:model.live="direction" class="mt-1 w-full rounded-lg border-slate-200 text-sm">
                    <option value="bull">Long</option><option value="bear">Short</option>
                </select></label>
            <label class="block"><span class="text-xs text-slate-500">Instrument</span>
                <input type="text" wire:model="instrument" class="mt-1 w-full rounded-lg border-slate-200 text-sm" placeholder="NIFTY"></label>
            <label class="block"><span class="text-xs text-slate-500">Timeframe</span>
                <select wire:model="timeframe" class="mt-1 w-full rounded-lg border-slate-200 text-sm">
                    @foreach (['m1','m2','m3','m4','m5','m10','m15','m30','h1','d1'] as $tf)<option value="{{ $tf }}">{{ $tf }}</option>@endforeach
                </select></label>
        </div>
    </section>

    {{-- indicators --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex items-center justify-between">
            <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Indicators</h2>
            <button type="button" wire:click="addIndicator" class="text-xs font-medium text-primary-600 hover:text-primary-700">+ add</button>
        </div>
        <div class="mt-3 space-y-2">
            @forelse ($indicators as $i => $ind)
                <div class="flex items-center gap-2" wire:key="ind-{{ $i }}">
                    <input type="text" wire:model="indicators.{{ $i }}.name" placeholder="name (ema5)" class="w-32 rounded-lg border-slate-200 text-sm">
                    <span class="text-slate-400">=</span>
                    <select wire:model="indicators.{{ $i }}.fn" class="rounded-lg border-slate-200 text-sm">
                        @foreach ($fns as $fn)<option value="{{ $fn }}">{{ strtoupper($fn) }}</option>@endforeach
                    </select>
                    <input type="number" wire:model="indicators.{{ $i }}.period" placeholder="period" class="w-24 rounded-lg border-slate-200 text-sm">
                    <button type="button" wire:click="removeIndicator({{ $i }})" class="text-slate-300 hover:text-rose-500">✕</button>
                </div>
            @empty
                <p class="text-xs text-slate-400">No indicators — price-only is fine (open/high/low/close).</p>
            @endforelse
        </div>
    </section>

    {{-- steps --}}
    <section class="space-y-3">
        <h2 class="px-1 text-[11px] font-semibold uppercase tracking-wide text-slate-400">The sequence (top → bottom = in order)</h2>

        @foreach ($steps as $i => $step)
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm" wire:key="step-{{ $i }}">
                <div class="flex items-center justify-between">
                    <span @class([
                        'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold',
                        'bg-sky-50 text-sky-700' => $step['kind'] === 'wait_for',
                        'bg-violet-50 text-violet-700' => $step['kind'] === 'mark',
                        'bg-emerald-50 text-emerald-700' => $step['kind'] === 'enter_when',
                    ])>
                        {{ $i + 1 }} · {{ \App\Livewire\Lab\StrategyBuilder::STEP_LABELS[$step['kind']] ?? $step['kind'] }}
                    </span>
                    <button type="button" wire:click="removeStep({{ $i }})" class="text-xs text-slate-300 hover:text-rose-500">remove</button>
                </div>

                @if ($step['kind'] === 'mark')
                    <label class="mt-3 block"><span class="text-xs text-slate-500">Name this candle (reference it later as name.high / name.low)</span>
                        <input type="text" wire:model.blur="steps.{{ $i }}.anchor" class="mt-1 w-48 rounded-lg border-slate-200 text-sm" placeholder="rejection"></label>
                @endif

                <div class="mt-3 space-y-2">
                    <p class="text-[11px] uppercase tracking-wide text-slate-400">{{ $step['kind'] === 'enter_when' ? 'Enter when ALL of these are true' : 'When ALL of these are true' }}</p>
                    @foreach ($step['conditions'] as $j => $cond)
                        <div class="flex items-center gap-2" wire:key="step-{{ $i }}-cond-{{ $j }}">
                            @if (! empty($cond['term']) || array_key_exists('term', $cond))
                                {{-- Glossary term reference — a defined candle pattern, not a comparison --}}
                                <span class="inline-flex items-center rounded-l-lg bg-violet-50 px-2.5 py-2 text-xs font-semibold text-violet-700">defined term</span>
                                <select wire:model.live="steps.{{ $i }}.conditions.{{ $j }}.term" class="rounded-lg border-slate-200 text-sm">
                                    @forelse ($glossary as $t)<option value="{{ $t['name'] }}">«{{ $t['name'] }}»</option>@empty<option value="">— define one below —</option>@endforelse
                                </select>
                                <span class="text-xs text-slate-400">candle</span>
                            @else
                                <select wire:model.live="steps.{{ $i }}.conditions.{{ $j }}.left" class="w-36 rounded-lg border-slate-200 font-mono text-sm">
                                    @foreach ($operandGroups as $group => $ops)
                                        <optgroup label="{{ $group }}">
                                            @foreach ($ops as $op)<option value="{{ $op }}">{{ $op }}</option>@endforeach
                                        </optgroup>
                                    @endforeach
                                    @if (($cond['left'] ?? '') !== '' && ! in_array($cond['left'], $operandList, true))
                                        <option value="{{ $cond['left'] }}">{{ $cond['left'] }}</option>
                                    @endif
                                </select>
                                <select wire:model.live="steps.{{ $i }}.conditions.{{ $j }}.op" class="rounded-lg border-slate-200 text-sm">
                                    @foreach ($operators as $val => $label)<option value="{{ $val }}">{{ $label }}</option>@endforeach
                                </select>
                                <input type="text" list="tg-operands" wire:model.blur="steps.{{ $i }}.conditions.{{ $j }}.right" class="w-36 rounded-lg border-slate-200 font-mono text-sm" placeholder="pick a field or type a number">
                            @endif
                            <button type="button" wire:click="removeCondition({{ $i }}, {{ $j }})" class="text-slate-300 hover:text-rose-500">✕</button>
                        </div>
                    @endforeach
                    <div class="flex items-center gap-3">
                        <button type="button" wire:click="addCondition({{ $i }})" class="text-xs font-medium text-primary-600 hover:text-primary-700">+ condition</button>
                        <button type="button" wire:click="addTermCondition({{ $i }})" class="text-xs font-medium text-violet-600 hover:text-violet-700">+ defined term</button>
                    </div>
                    @if (! empty($stepNotes[$i]))
                        <p class="mt-1 rounded-md bg-slate-50 px-2.5 py-1.5 text-xs italic text-slate-600">“{{ $stepNotes[$i] }}”</p>
                    @endif
                </div>
            </div>
        @endforeach

        <div class="flex flex-wrap gap-2 px-1">
            <button type="button" wire:click="addStep('wait_for')" class="rounded-lg border border-sky-200 bg-sky-50 px-3 py-1.5 text-xs font-medium text-sky-700 hover:bg-sky-100">+ Wait for</button>
            <button type="button" wire:click="addStep('mark')" class="rounded-lg border border-violet-200 bg-violet-50 px-3 py-1.5 text-xs font-medium text-violet-700 hover:bg-violet-100">+ Mark a candle</button>
            <button type="button" wire:click="addStep('enter_when')" class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-700 hover:bg-emerald-100">+ When → Enter</button>
        </div>
        <p class="px-1 text-[11px] text-slate-400">Pick the left side from the menu (price, candle shape, your indicators, marked candles). The right side is the same menu — or just type a number.</p>
    </section>

    {{-- glossary --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex items-center justify-between">
            <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Glossary <span class="font-normal normal-case text-slate-400">— defined candle patterns</span></h2>
            <button type="button" wire:click="addGlossaryTerm" class="text-xs font-medium text-violet-600 hover:text-violet-700">+ term</button>
        </div>
        <p class="mt-2 text-sm text-slate-500">
            A <strong>defined term</strong> is a candle shape you name once and reuse in any step. Instead of spelling out
            “long upper wick, small body” every time, you define <span class="font-mono">«rejection»</span> with the sliders and
            then just pick it as a <span class="text-violet-600">defined term</span> in a Wait-for / Mark / Enter step. The
            sliders are shares of the whole candle: a <em>rejection</em> is mostly wick, barely any body.
        </p>

        <div class="mt-4 space-y-3">
            @forelse ($glossary as $i => $term)
                <div class="rounded-xl bg-slate-50 p-4" wire:key="gloss-{{ $i }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-xs text-slate-500">Call it</span>
                        <span class="text-slate-400">«</span>
                        <input type="text" wire:model.blur="glossary.{{ $i }}.name" class="w-36 rounded-lg border-slate-200 font-mono text-sm" placeholder="rejection">
                        <span class="text-slate-400">»</span>
                        <span class="text-xs text-slate-500">— wick on the</span>
                        <select wire:model.live="glossary.{{ $i }}.side" class="rounded-lg border-slate-200 text-sm">
                            <option value="top">top (rejection of higher prices → short)</option>
                            <option value="bottom">bottom (rejection of lower prices → long)</option>
                        </select>
                        <button type="button" wire:click="removeGlossaryTerm({{ $i }})" class="ml-auto text-slate-300 hover:text-rose-500">✕</button>
                    </div>
                    <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="block">
                            <span class="text-xs text-slate-500">Wick is at least <span class="font-mono text-slate-700">{{ $term['minWick'] ?? 50 }}%</span> of the candle</span>
                            <input type="range" min="0" max="100" step="5" wire:model.live="glossary.{{ $i }}.minWick" class="mt-1 w-full accent-violet-600">
                        </label>
                        <label class="block">
                            <span class="text-xs text-slate-500">Body is at most <span class="font-mono text-slate-700">{{ $term['maxBody'] ?? 30 }}%</span> of the candle</span>
                            <input type="range" min="0" max="100" step="5" wire:model.live="glossary.{{ $i }}.maxBody" class="mt-1 w-full accent-violet-600">
                        </label>
                    </div>
                    <p class="mt-2 rounded-md bg-white px-2.5 py-1.5 text-xs italic text-slate-600">
                        “«{{ $term['name'] ?: 'term' }}» = a candle whose {{ ($term['side'] ?? 'top') === 'bottom' ? 'lower' : 'upper' }} wick is ≥ {{ $term['minWick'] ?? 50 }}% of its range and whose body is ≤ {{ $term['maxBody'] ?? 30 }}% — price pushed {{ ($term['side'] ?? 'top') === 'bottom' ? 'down' : 'up' }} and was refused.”
                    </p>
                </div>
            @empty
                <p class="text-xs text-slate-400">No defined terms yet. Add one to capture a candle shape like “rejection” once and reuse it.</p>
            @endforelse
        </div>
    </section>

    {{-- invalidation & timeout --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Invalidation &amp; timeout <span class="font-normal normal-case text-slate-400">— optional</span></h2>
        <p class="mt-2 text-sm text-slate-500">
            Between the first step and your entry, you’re <em>waiting</em> for the setup to complete. But the market can
            ruin the idea before you ever get in. These two controls say <strong>when to give up on a half-built setup and
            start watching from scratch</strong> — so a broken or stale setup never fires a trade.
        </p>

        {{-- invalidation --}}
        <div class="mt-4 rounded-xl bg-slate-50 p-4">
            <div class="flex items-center justify-between">
                <h3 class="text-sm font-semibold text-slate-700">Invalidation — what kills the idea</h3>
                <button type="button" wire:click="addInvalidation" class="text-xs font-medium text-primary-600 hover:text-primary-700">+ condition</button>
            </div>
            <p class="mt-1 text-xs leading-relaxed text-slate-500">
                If <strong>any</strong> of these becomes true while you’re waiting, the setup is dead — forget the candle you
                marked and begin again. <span class="text-slate-400">Example: a rejection short needs price extended <em>above</em>
                the EMA. The moment price falls back and touches it (<span class="font-mono">low ≤ ema5</span>), the premise is
                gone — so reset.</span> Your entry still wins on the bar it triggers, even if it also touches the line.
            </p>

            <div class="mt-3 space-y-2">
                @forelse ($invalidation as $i => $cond)
                    <div class="flex items-center gap-2" wire:key="inv-{{ $i }}">
                        <select wire:model.live="invalidation.{{ $i }}.left" class="w-36 rounded-lg border-slate-200 font-mono text-sm">
                            @foreach ($operandGroups as $group => $ops)
                                <optgroup label="{{ $group }}">
                                    @foreach ($ops as $op)<option value="{{ $op }}">{{ $op }}</option>@endforeach
                                </optgroup>
                            @endforeach
                            @if (($cond['left'] ?? '') !== '' && ! in_array($cond['left'], $operandList, true))
                                <option value="{{ $cond['left'] }}">{{ $cond['left'] }}</option>
                            @endif
                        </select>
                        <select wire:model.live="invalidation.{{ $i }}.op" class="rounded-lg border-slate-200 text-sm">
                            @foreach ($operators as $val => $label)<option value="{{ $val }}">{{ $label }}</option>@endforeach
                        </select>
                        <input type="text" list="tg-operands" wire:model.blur="invalidation.{{ $i }}.right" class="w-36 rounded-lg border-slate-200 font-mono text-sm" placeholder="pick a field or type a number">
                        <button type="button" wire:click="removeInvalidation({{ $i }})" class="text-slate-300 hover:text-rose-500">✕</button>
                    </div>
                @empty
                    <p class="text-xs text-slate-400">No invalidation — once the setup starts, it waits forever for its trigger.</p>
                @endforelse
                @if (! empty($invalidationNote))
                    <p class="mt-1 rounded-md bg-white px-2.5 py-1.5 text-xs italic text-slate-600">“Reset the setup if {{ $invalidationNote }} — the entry trigger still wins on its own bar.”</p>
                @endif
            </div>
        </div>

        {{-- timeout --}}
        <div class="mt-3 rounded-xl bg-slate-50 p-4">
            <h3 class="text-sm font-semibold text-slate-700">Timeout — how long the setup stays valid</h3>
            <p class="mt-1 text-xs leading-relaxed text-slate-500">
                If your entry hasn’t fired within this many bars of the setup starting, drop it. A signal that takes too long
                isn’t the same trade — the context has moved on. <span class="text-slate-400">Leave blank for no limit.</span>
            </p>
            <label class="mt-3 flex items-center gap-2">
                <span class="text-xs text-slate-500">Give up after</span>
                <input type="number" min="1" wire:model.blur="timeout" class="w-20 rounded-lg border-slate-200 text-sm" placeholder="8">
                <span class="text-xs text-slate-500">bars</span>
            </label>
        </div>
    </section>

    {{-- risk --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Risk</h2>
        <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <p class="text-xs font-medium text-slate-600">Stop</p>
                <select wire:model.live="risk.stopKind" class="mt-1 w-full rounded-lg border-slate-200 text-sm">
                    <option value="anchor">a candle's high/low</option><option value="pct">percent</option><option value="points">points</option>
                </select>
                @if ($risk['stopKind'] === 'anchor')
                    <div class="mt-2 flex gap-2">
                        <input type="text" wire:model.blur="risk.stopAnchor" class="w-32 rounded-lg border-slate-200 font-mono text-sm" placeholder="previous">
                        <select wire:model.live="risk.stopField" class="rounded-lg border-slate-200 text-sm"><option value="high">high</option><option value="low">low</option></select>
                    </div>
                @else
                    <input type="number" wire:model.blur="risk.stopValue" class="mt-2 w-32 rounded-lg border-slate-200 text-sm" placeholder="{{ $risk['stopKind'] === 'pct' ? '1' : '20' }}">
                @endif
            </div>
            <div>
                <p class="text-xs font-medium text-slate-600">Target</p>
                <select wire:model.live="risk.targetKind" class="mt-1 w-full rounded-lg border-slate-200 text-sm">
                    <option value="r">risk-reward (1 : R)</option><option value="pct">percent</option><option value="points">points</option>
                </select>
                @if ($risk['targetKind'] === 'r')
                    <div class="mt-2 flex items-center gap-1.5 text-sm text-slate-600">1 :
                        <input type="number" wire:model.blur="risk.targetR" class="w-20 rounded-lg border-slate-200 text-sm" placeholder="3"></div>
                @else
                    <input type="number" wire:model.blur="risk.targetValue" class="mt-2 w-32 rounded-lg border-slate-200 text-sm" placeholder="{{ $risk['targetKind'] === 'pct' ? '3' : '60' }}">
                @endif
            </div>
        </div>
        @if (! empty($riskNote))
            <p class="mt-3 rounded-md bg-slate-50 px-2.5 py-1.5 text-xs italic text-slate-600">“{{ $riskNote }}”</p>
        @endif
    </section>

    {{-- thesis (pre-registration → enables the Thesis vs Reality verdict) --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Thesis — what you expect (graded later against reality)</h2>

        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label class="block"><span class="text-xs text-slate-500">Edge (why it works)</span>
                <select wire:model="edge" class="mt-1 w-full rounded-lg border-slate-200 text-sm">
                    @foreach ($edges as $val => $label)<option value="{{ $val }}">{{ $label }}</option>@endforeach
                </select></label>
            <label class="block"><span class="text-xs text-slate-500">Predicted failure (if it bleeds, why?)</span>
                <select wire:model="predictedFailure" class="mt-1 w-full rounded-lg border-slate-200 text-sm">
                    @foreach ($failures as $val => $label)<option value="{{ $val }}">{{ $label }}</option>@endforeach
                </select></label>
            <label class="block"><span class="text-xs text-slate-500">Frequency</span>
                <select wire:model="frequency" class="mt-1 w-full rounded-lg border-slate-200 text-sm">
                    @foreach ($frequencies as $val => $label)<option value="{{ $val }}">{{ $label }}</option>@endforeach
                </select></label>
            <label class="block"><span class="text-xs text-slate-500">Holding</span>
                <select wire:model="holding" class="mt-1 w-full rounded-lg border-slate-200 text-sm">
                    @foreach ($holdings as $val => $label)<option value="{{ $val }}">{{ $label }}</option>@endforeach
                </select></label>
        </div>

        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <p class="text-xs font-medium text-emerald-700">Works in</p>
                <div class="mt-1.5 flex flex-wrap gap-1.5">
                    @foreach ($regimes as $val => $label)
                        <label class="inline-flex cursor-pointer items-center gap-1 rounded-full border border-slate-200 px-2 py-0.5 text-xs text-slate-600 has-[:checked]:border-emerald-300 has-[:checked]:bg-emerald-50 has-[:checked]:text-emerald-700">
                            <input type="checkbox" value="{{ $val }}" wire:model="worksRegimes" class="hidden">{{ $label }}
                        </label>
                    @endforeach
                </div>
            </div>
            <div>
                <p class="text-xs font-medium text-rose-700">Avoid</p>
                <div class="mt-1.5 flex flex-wrap gap-1.5">
                    @foreach ($regimes as $val => $label)
                        <label class="inline-flex cursor-pointer items-center gap-1 rounded-full border border-slate-200 px-2 py-0.5 text-xs text-slate-600 has-[:checked]:border-rose-300 has-[:checked]:bg-rose-50 has-[:checked]:text-rose-700">
                            <input type="checkbox" value="{{ $val }}" wire:model="avoidRegimes" class="hidden">{{ $label }}
                        </label>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <label class="block"><span class="text-xs text-slate-500">Win rate %</span><input type="number" wire:model="expWin" class="mt-1 w-full rounded-lg border-slate-200 text-sm"></label>
            <label class="block"><span class="text-xs text-slate-500">Profit factor</span><input type="number" step="0.1" wire:model="expPf" class="mt-1 w-full rounded-lg border-slate-200 text-sm"></label>
            <label class="block"><span class="text-xs text-slate-500">Max drawdown %</span><input type="number" wire:model="expDd" class="mt-1 w-full rounded-lg border-slate-200 text-sm"></label>
            <label class="block"><span class="text-xs text-slate-500">Trades / month</span><input type="number" wire:model="expTrades" class="mt-1 w-full rounded-lg border-slate-200 text-sm"></label>
        </div>

        <div class="mt-4">
            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Kill-switches (any breach → do not deploy)</p>
            <div class="mt-2 flex flex-wrap items-end gap-3">
                <label class="block"><span class="text-xs text-slate-500">Max DD %</span><input type="number" wire:model="failDd" class="mt-1 w-24 rounded-lg border-slate-200 text-sm"></label>
                <label class="block"><span class="text-xs text-slate-500">Min win %</span><input type="number" wire:model="failWin" class="mt-1 w-24 rounded-lg border-slate-200 text-sm"></label>
                <label class="block"><span class="text-xs text-slate-500">Min PF</span><input type="number" step="0.1" wire:model="failPf" class="mt-1 w-24 rounded-lg border-slate-200 text-sm"></label>
                <label class="inline-flex items-center gap-1.5 pb-2 text-sm text-slate-600"><input type="checkbox" wire:model="failBeatFd" class="rounded border-slate-300">must beat FD (~7%)</label>
            </div>
        </div>

        <div class="mt-4">
            <label class="block"><span class="text-xs text-slate-500">Confidence (before evidence): <span class="font-semibold text-slate-800">{{ $confidence }}/10</span></span>
                <input type="range" min="1" max="10" wire:model.live="confidence" class="mt-1 w-full sm:w-72"></label>
        </div>
    </section>

    <div class="flex justify-end">
        <button type="button" wire:click="save" wire:loading.attr="disabled"
            class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 disabled:opacity-50">
            <span wire:loading.remove wire:target="save">Save &amp; backtest →</span>
            <span wire:loading wire:target="save">Saving…</span>
        </button>
    </div>
</div>
