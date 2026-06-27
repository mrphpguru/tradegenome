<div class="space-y-5" wire:key="wizard-{{ $draftId }}">
    @php
        use App\Domain\Validation\Enums\{ThesisIntent, EdgeThesis, TradeFrequency, HoldingExpectation, PredictedFailure, CapitalPlanMode, Regime, Operator};
        $steps = ['Intent','Claim','Market','Thesis','Risk & Capital','Rules','Position','Fingerprint','Lock'];
        // ring + scroll target when a blocker points the trader at this field
        $hl = fn ($key) => $highlight === $key ? 'rounded-lg p-1 -m-1 ring-2 ring-amber-400 ring-offset-2 transition' : '';
    @endphp

    <a href="{{ route('lab.home') }}" wire:navigate class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-slate-700">
        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 010 1.06L9.06 10l3.73 3.71a.75.75 0 11-1.06 1.06l-4.25-4.24a.75.75 0 010-1.06l4.25-4.24a.75.75 0 011.06 0z" clip-rule="evenodd"/></svg>
        Strategy Lab
    </a>

    {{-- Stepper --}}
    <nav class="flex flex-wrap items-center gap-1 text-xs">
        @foreach ($steps as $i => $label)
            <button type="button" wire:click="goTo({{ $i }})"
                @class([
                    'rounded-full px-2.5 py-1 font-medium transition',
                    'bg-primary-600 text-white' => $step === $i,
                    'text-slate-500 hover:bg-slate-100' => $step !== $i,
                ])>{{ $i }} · {{ $label }}</button>
            @if (! $loop->last)<span class="text-slate-300">›</span>@endif
        @endforeach
    </nav>

    <div class="grid grid-cols-1 gap-5 lg:grid-cols-[1fr_300px]">
        {{-- ============ Step body ============ --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"
            wire:key="form-{{ $step }}-{{ $highlight }}"
            x-data x-init="$nextTick(() => $el.querySelector('[data-hl]')?.scrollIntoView({ behavior: 'smooth', block: 'center' }))">

            @if ($step === 0)
                <h2 class="text-base font-semibold text-slate-900">Why are you opening this study?</h2>
                <div class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 {{ $hl('intent') }}" @if ($highlight === 'intent') data-hl @endif>
                    @foreach (ThesisIntent::cases() as $c)
                        <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm hover:bg-slate-50">
                            <input type="radio" wire:model="intent" value="{{ $c->value }}" class="text-primary-600 focus:ring-primary-500/40">
                            {{ $c->label() }}
                        </label>
                    @endforeach
                </div>
                @if ($intent === 'replace_losing')
                    <p class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-700">Replacing a loser is often revenge — the evidence will be held to a higher bar.</p>
                @endif

            @elseif ($step === 1)
                <h2 class="text-base font-semibold text-slate-900">What's the claim, and who's making it?</h2>
                <div class="mt-3 space-y-3">
                    <label class="block {{ $hl('name') }}" @if ($highlight === 'name') data-hl @endif><span class="text-xs font-medium text-slate-500">Study name</span>
                        <input type="text" wire:model.blur="name" placeholder="e.g. EMA Triple Trend" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30"></label>
                    <label class="block"><span class="text-xs font-medium text-slate-500">Source</span>
                        <select wire:model="source" class="mt-1 block w-full rounded-lg border-slate-200 text-sm">
                            <option value="own_idea">My own idea</option>
                            <option value="plain_english">Someone described it</option>
                            <option value="influencer">An influencer / video / blog</option>
                        </select></label>
                    <label class="block"><span class="text-xs font-medium text-slate-500">Source link (optional)</span>
                        <input type="url" wire:model.blur="sourceUrl" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                    <div class="grid grid-cols-3 gap-3">
                        <label class="block"><span class="text-xs font-medium text-slate-500">Claimed win % (min)</span>
                            <input type="number" wire:model.blur="claimWinMin" min="0" max="100" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                        <label class="block"><span class="text-xs font-medium text-slate-500">(max)</span>
                            <input type="number" wire:model.blur="claimWinMax" min="0" max="100" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                        <label class="block"><span class="text-xs font-medium text-slate-500">Claimed PF</span>
                            <input type="number" step="0.1" wire:model.blur="claimPf" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                    </div>
                    <label class="block"><span class="text-xs font-medium text-slate-500">Notes</span>
                        <textarea wire:model.blur="notes" rows="2" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></textarea></label>
                    <p class="text-[11px] text-slate-400">The claim is recorded as a hypothesis — the evidence will confront it, never trust it.</p>
                </div>

            @elseif ($step === 2)
                <h2 class="text-base font-semibold text-slate-900">What does it trade?</h2>
                <div class="mt-3 grid grid-cols-2 gap-3">
                    <label class="block {{ $hl('scope') }}" @if ($highlight === 'scope') data-hl @endif><span class="text-xs font-medium text-slate-500">Instrument</span>
                        <select wire:model="instrument" class="mt-1 block w-full rounded-lg border-slate-200 text-sm">
                            <option value="">—</option>
                            @foreach (['NIFTY','BANKNIFTY','NATURALGAS','CRUDEOIL','RELIANCE','SENSEX'] as $ins)
                                <option value="{{ $ins }}">{{ $ins }}</option>
                            @endforeach
                        </select></label>
                    <label class="block"><span class="text-xs font-medium text-slate-500">Timeframe</span>
                        <select wire:model="timeframe" class="mt-1 block w-full rounded-lg border-slate-200 text-sm">
                            @foreach (['m1','m5','m15','h1','d1'] as $tf)<option value="{{ $tf }}">{{ $tf }}</option>@endforeach
                        </select></label>
                    <label class="block {{ $hl('direction') }}" @if ($highlight === 'direction') data-hl @endif><span class="text-xs font-medium text-slate-500">Direction</span>
                        <select wire:model.live="direction" class="mt-1 block w-full rounded-lg border-slate-200 text-sm">
                            <option value="bull">Long</option><option value="bear">Short</option><option value="both">Both</option>
                        </select></label>
                    <label class="block"><span class="text-xs font-medium text-slate-500">Style</span>
                        <select wire:model="style" class="mt-1 block w-full rounded-lg border-slate-200 text-sm">
                            @foreach (['intraday','swing','positional','options'] as $st)<option value="{{ $st }}">{{ ucfirst($st) }}</option>@endforeach
                        </select></label>
                </div>
                @if ($direction === 'both')
                    <p class="mt-3 rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-700">DSL Gap — the engine runs one direction. Create separate long and short studies.</p>
                @endif

            @elseif ($step === 3)
                <h2 class="text-base font-semibold text-slate-900">The thesis — why &amp; where should this work?</h2>
                <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <label class="block {{ $hl('edge') }}" @if ($highlight === 'edge') data-hl @endif><span class="text-xs font-medium text-slate-500">Edge (the WHY)</span>
                        <select wire:model="edgeThesis" class="mt-1 block w-full rounded-lg border-slate-200 text-sm">
                            <option value="">—</option>@foreach (EdgeThesis::cases() as $c)<option value="{{ $c->value }}">{{ $c->label() }}</option>@endforeach
                        </select></label>
                    <label class="block {{ $hl('frequency') }}" @if ($highlight === 'frequency') data-hl @endif><span class="text-xs font-medium text-slate-500">Frequency</span>
                        <select wire:model="frequency" class="mt-1 block w-full rounded-lg border-slate-200 text-sm">
                            <option value="">—</option>@foreach (TradeFrequency::cases() as $c)<option value="{{ $c->value }}">{{ $c->label() }}</option>@endforeach
                        </select></label>
                    <label class="block {{ $hl('holding') }}" @if ($highlight === 'holding') data-hl @endif><span class="text-xs font-medium text-slate-500">Holding</span>
                        <select wire:model="holding" class="mt-1 block w-full rounded-lg border-slate-200 text-sm">
                            <option value="">—</option>@foreach (HoldingExpectation::cases() as $c)<option value="{{ $c->value }}">{{ $c->label() }}</option>@endforeach
                        </select></label>
                </div>
                <div class="mt-4 grid grid-cols-2 gap-4 {{ $hl('regime') }}" @if ($highlight === 'regime') data-hl @endif>
                    <div><span class="text-xs font-medium text-slate-500">Works in (the WHERE)</span>
                        <div class="mt-1 space-y-1">
                            @foreach (Regime::cases() as $r) @if ($r !== Regime::Unknown)
                                <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" wire:model="regimeWorks" value="{{ $r->value }}" class="rounded text-primary-600">{{ ucwords(str_replace('_',' ',$r->value)) }}</label>
                            @endif @endforeach
                        </div></div>
                    <div><span class="text-xs font-medium text-slate-500">Avoid in</span>
                        <div class="mt-1 space-y-1">
                            @foreach (Regime::cases() as $r) @if ($r !== Regime::Unknown)
                                <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" wire:model="regimeAvoid" value="{{ $r->value }}" class="rounded text-rose-500">{{ ucwords(str_replace('_',' ',$r->value)) }}</label>
                            @endif @endforeach
                        </div></div>
                </div>

            @elseif ($step === 4)
                <h2 class="text-base font-semibold text-slate-900">When would you kill it, and how much would you risk?</h2>
                <p class="mt-1 text-xs font-medium uppercase tracking-wide text-slate-400 {{ $hl('failure') }}" @if ($highlight === 'failure') data-hl @endif>Failure criteria (the WHEN)</p>
                <div class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <label class="block"><span class="text-xs text-slate-500">Max DD %</span><input type="number" wire:model.blur="failMaxDd" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                    <label class="block"><span class="text-xs text-slate-500">Min win %</span><input type="number" wire:model.blur="failMinWin" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                    <label class="block"><span class="text-xs text-slate-500">Min PF</span><input type="number" step="0.1" wire:model.blur="failMinPf" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                    <label class="block"><span class="text-xs text-slate-500">Max fwd dev %</span><input type="number" wire:model.blur="failMaxDev" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                </div>
                <label class="mt-2 flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" wire:model="failBeatFd" class="rounded text-primary-600">Must beat an FD (~7% risk-free)</label>

                <p class="mt-4 text-xs font-medium uppercase tracking-wide text-slate-400 {{ $hl('capital') }}" @if ($highlight === 'capital') data-hl @endif>Capital plan (the HOW MUCH)</p>
                <div class="mt-2 grid grid-cols-3 gap-3">
                    <label class="block"><span class="text-xs text-slate-500">Plan</span>
                        <select wire:model.live="capitalMode" class="mt-1 block w-full rounded-lg border-slate-200 text-sm">
                            <option value="">—</option>@foreach (CapitalPlanMode::cases() as $c)<option value="{{ $c->value }}">{{ $c->label() }}</option>@endforeach
                        </select></label>
                    <label class="block"><span class="text-xs text-slate-500">Amount ₹</span><input type="number" wire:model.blur="capitalAmount" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                    <label class="block"><span class="text-xs text-slate-500">% of book</span><input type="number" wire:model.blur="capitalPct" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                </div>

                <p class="mt-4 text-xs font-medium uppercase tracking-wide text-slate-400 {{ $hl('confidence') }}" @if ($highlight === 'confidence') data-hl @endif>Confidence before testing</p>
                <input type="range" min="1" max="10" wire:model.live="confidence" class="mt-2 w-full accent-primary-600">
                <p class="text-xs text-slate-500">{{ $confidence ?? '—' }} / 10</p>

            @elseif ($step === 5)
                <h2 class="text-base font-semibold text-slate-900">The exact rules</h2>

                <div class="mt-3 flex items-center justify-between">
                    <p class="text-xs font-medium uppercase tracking-wide text-slate-400">Indicators</p>
                    <button type="button" wire:click="addIndicator" class="text-xs font-medium text-primary-600 hover:text-primary-700">+ add</button>
                </div>
                @foreach ($rules['indicators'] as $i => $ind)
                    <div class="mt-2 flex items-center gap-2" wire:key="ind-{{ $i }}">
                        <select wire:model.live="rules.indicators.{{ $i }}.fn" class="rounded-lg border-slate-200 text-xs">
                            @foreach (['ema','sma','rsi','vwap','atr'] as $fn)<option value="{{ $fn }}">{{ strtoupper($fn) }}</option>@endforeach
                        </select>
                        @if (($ind['fn'] ?? '') !== 'vwap')
                            <select wire:model="rules.indicators.{{ $i }}.input" class="rounded-lg border-slate-200 text-xs">
                                @foreach (['close','open','high','low'] as $f)<option value="{{ $f }}">{{ $f }}</option>@endforeach
                            </select>
                            <input type="number" wire:model.live="rules.indicators.{{ $i }}.period" placeholder="period" class="w-20 rounded-lg border-slate-200 text-xs">
                        @endif
                        <span class="rounded bg-emerald-50 px-1.5 py-0.5 font-mono text-[11px] text-emerald-700">→ {{ ($ind['fn'] ?? '') === 'vwap' ? 'vwap' : strtolower($ind['fn'] ?? '').(int) ($ind['period'] ?? 0) }}</span>
                        <button type="button" wire:click="removeIndicator({{ $i }})" class="text-slate-400 hover:text-rose-600">✕</button>
                    </div>
                @endforeach
                <p class="mt-1 text-[11px] text-slate-400">Reference an indicator by the green name (e.g. <span class="font-mono">ema5</span>), or type a number. For time-of-day rules (enter after 9:30, square off at 3:15) use <span class="font-medium text-slate-500">Session Rules</span> below — no clock math needed.</p>

                <div class="mt-4 flex items-center justify-between {{ $hl('rules') }}" @if ($highlight === 'rules') data-hl @endif>
                    <p class="text-xs font-medium uppercase tracking-wide text-slate-400">Entry · <select wire:model="rules.entry.mode" class="rounded border-slate-200 text-[11px]"><option value="all">ALL</option><option value="any">ANY</option></select> of</p>
                    <button type="button" wire:click="addEntryCondition" class="text-xs font-medium text-primary-600 hover:text-primary-700">+ add</button>
                </div>
                @foreach ($rules['entry']['conditions'] as $i => $c)
                    <div class="mt-2 flex flex-wrap items-center gap-2" wire:key="ec-{{ $i }}">
                        <select wire:model.live="rules.entry.conditions.{{ $i }}.left" class="rounded-lg border-slate-200 text-xs">@foreach ($series as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach</select>
                        <select wire:model.live="rules.entry.conditions.{{ $i }}.op" class="rounded-lg border-slate-200 text-xs">@foreach (Operator::cases() as $o)<option value="{{ $o->value }}">{{ $o->label() }}</option>@endforeach</select>
                        <select wire:model.live="rules.entry.conditions.{{ $i }}.right" class="rounded-lg border-slate-200 text-xs">
                            <option value="">— pick —</option>@foreach ($series as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
                        </select>
                        <span class="text-[11px] text-slate-400">or #</span>
                        <input type="number" step="any" wire:model.live="rules.entry.conditions.{{ $i }}.rightNum" placeholder="num" class="w-20 rounded-lg border-slate-200 text-xs">
                        <button type="button" wire:click="removeEntryCondition({{ $i }})" class="text-slate-400 hover:text-rose-600">✕</button>
                    </div>
                @endforeach
                @if (! empty($entryNote))
                    <p class="mt-2 rounded-md bg-slate-50 px-2.5 py-1.5 text-xs italic text-slate-600">“{{ $entryNote }}”</p>
                @endif

                <div class="mt-4 flex items-center justify-between">
                    <p class="text-xs font-medium uppercase tracking-wide text-slate-400">Exit — signal (<select wire:model="rules.exit.signal.mode" class="rounded border-slate-200 text-[11px]"><option value="any">ANY</option><option value="all">ALL</option></select>)</p>
                    <button type="button" wire:click="addExitCondition" class="text-xs font-medium text-primary-600 hover:text-primary-700">+ add</button>
                </div>
                @foreach ($rules['exit']['signal']['conditions'] as $i => $c)
                    <div class="mt-2 flex flex-wrap items-center gap-2" wire:key="xc-{{ $i }}">
                        @if (! empty($c['consecutive']))
                            <input type="number" min="2" wire:model="rules.exit.signal.conditions.{{ $i }}.bars" class="w-14 rounded-lg border-slate-200 text-xs" title="bars">
                            <span class="text-xs text-slate-500">consecutive bars where</span>
                        @endif
                        <select wire:model.live="rules.exit.signal.conditions.{{ $i }}.left" class="rounded-lg border-slate-200 text-xs">@foreach ($series as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach</select>
                        <select wire:model.live="rules.exit.signal.conditions.{{ $i }}.op" class="rounded-lg border-slate-200 text-xs">@foreach (Operator::cases() as $o)<option value="{{ $o->value }}">{{ $o->label() }}</option>@endforeach</select>
                        <select wire:model.live="rules.exit.signal.conditions.{{ $i }}.right" class="rounded-lg border-slate-200 text-xs">
                            <option value="">— pick —</option>@foreach ($series as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
                        </select>
                        <span class="text-[11px] text-slate-400">or #</span>
                        <input type="number" step="any" wire:model.live="rules.exit.signal.conditions.{{ $i }}.rightNum" placeholder="num" class="w-16 rounded-lg border-slate-200 text-xs">
                        <label class="flex items-center gap-1 text-[11px] text-slate-500"><input type="checkbox" wire:model.live="rules.exit.signal.conditions.{{ $i }}.consecutive" class="rounded text-primary-600">N-bar streak</label>
                        <button type="button" wire:click="removeExitCondition({{ $i }})" class="text-slate-400 hover:text-rose-600">✕</button>
                    </div>
                @endforeach
                @if (! empty($exitNote))
                    <p class="mt-2 rounded-md bg-slate-50 px-2.5 py-1.5 text-xs italic text-slate-600">“{{ $exitNote }}”</p>
                @endif
                <div class="mt-3 grid grid-cols-2 gap-3 text-xs">
                    <label class="flex items-center gap-2"><span class="text-slate-500">Stop</span>
                        <select wire:model.live="rules.exit.stop.type" class="rounded-lg border-slate-200 text-xs"><option value="none">none</option><option value="points">points</option><option value="pct">%</option><option value="atr">ATR×</option></select>
                        @if (in_array($rules['exit']['stop']['type'] ?? 'none', ['points','pct']))<input type="number" step="0.1" wire:model="rules.exit.stop.value" class="w-20 rounded-lg border-slate-200 text-xs">@endif
                        @if (($rules['exit']['stop']['type'] ?? '') === 'atr')<input type="text" wire:model="rules.exit.stop.ref" placeholder="atr14" class="w-20 rounded-lg border-slate-200 text-xs"><input type="number" step="0.1" wire:model="rules.exit.stop.mult" placeholder="×" class="w-14 rounded-lg border-slate-200 text-xs">@endif
                    </label>
                    <label class="flex items-center gap-2"><span class="text-slate-500">Time</span>
                        <input type="checkbox" wire:model.live="rules.exit.time.enabled" class="rounded text-primary-600">
                        @if (! empty($rules['exit']['time']['enabled']))<input type="number" wire:model="rules.exit.time.bars" placeholder="bars" class="w-20 rounded-lg border-slate-200 text-xs">@endif
                    </label>
                </div>
                @if ($style === 'intraday')
                    <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50/60 p-3">
                        <div class="flex items-center justify-between">
                            <p class="text-xs font-medium uppercase tracking-wide text-slate-400">Session rules</p>
                            <span class="text-[11px] text-slate-400">intraday</span>
                        </div>
                        <p class="mt-0.5 text-[11px] text-slate-400">When during the day can this strategy trade? Applies to every trade.</p>

                        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Entry timing</p>
                                <label class="mt-1.5 flex items-center gap-2 text-sm text-slate-700">
                                    <input type="checkbox" wire:model.live="sessionEnterOn" class="rounded text-primary-600">
                                    <span class="w-40">Enter only after</span>
                                    <input type="time" wire:model.blur="rules.session.enterAfter" @disabled(! $sessionEnterOn) class="rounded-lg border-slate-200 text-xs disabled:bg-slate-100 disabled:text-slate-400">
                                </label>
                                <label class="mt-1.5 flex items-center gap-2 text-sm text-slate-700">
                                    <input type="checkbox" wire:model.live="sessionNoEntryOn" class="rounded text-primary-600">
                                    <span class="w-40">Stop new entries after <span class="text-slate-400">(optional)</span></span>
                                    <input type="time" wire:model.blur="rules.session.noEntryAfter" @disabled(! $sessionNoEntryOn) class="rounded-lg border-slate-200 text-xs disabled:bg-slate-100 disabled:text-slate-400">
                                </label>
                            </div>
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Exit timing</p>
                                <label class="mt-1.5 flex items-center gap-2 text-sm text-slate-700">
                                    <input type="checkbox" wire:model.live="sessionSquareOffOn" class="rounded text-primary-600">
                                    <span class="w-40">Square off all positions at</span>
                                    <input type="time" wire:model.blur="rules.session.squareOffAt" @disabled(! $sessionSquareOffOn) class="rounded-lg border-slate-200 text-xs disabled:bg-slate-100 disabled:text-slate-400">
                                </label>
                            </div>
                        </div>
                    </div>
                @endif

                <datalist id="series-list">@foreach ($series as $s)<option value="{{ $s }}">@endforeach</datalist>

            @elseif ($step === 6)
                <h2 class="text-base font-semibold text-slate-900">Position management</h2>
                <p class="mt-1 text-sm text-slate-500">How much do you take, and how do you scale out? Leave size blank to test a single full-size exit.</p>

                @php
                    $entryQty = (int) ($posEntryQty ?? 0);
                    $partialQty = (int) ($posPartialQty ?? 0);
                    $runnerQty = $entryQty - ($posPartialOn ? $partialQty : 0);
                    $partialInvalid = $posPartialOn && $entryQty > 0 && ($partialQty < 1 || $partialQty >= $entryQty);
                @endphp

                <div class="mt-4 rounded-xl border border-slate-200 bg-slate-50/60 p-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Entry size</p>
                    <div class="mt-2 flex items-end gap-3">
                        <label class="block"><span class="text-xs text-slate-500">Quantity</span>
                            <input type="number" min="1" step="1" wire:model.blur="posEntryQty" placeholder="e.g. 3" class="mt-1 block w-28 rounded-lg border-slate-200 text-sm"></label>
                        <label class="block"><span class="text-xs text-slate-500">Unit</span>
                            <select wire:model.blur="posEntryUnit" class="mt-1 block rounded-lg border-slate-200 text-sm">
                                <option value="lots">lots</option><option value="qty">qty</option>
                            </select></label>
                    </div>
                </div>

                <div class="mt-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                        <input type="checkbox" wire:model.live="posPartialOn" class="rounded text-primary-600">
                        Book a partial profit at a target
                    </label>
                    @if ($posPartialOn)
                        <div class="mt-2 flex flex-wrap items-end gap-3">
                            <label class="block"><span class="text-xs text-slate-500">Take profit after</span>
                                <div class="mt-1 flex items-center gap-1"><input type="number" min="0" step="0.5" wire:model.blur="posPartialPoints" class="w-24 rounded-lg border-slate-200 text-sm"><span class="text-xs text-slate-400">points</span></div></label>
                            <label class="block"><span class="text-xs text-slate-500">Close</span>
                                <div class="mt-1 flex items-center gap-1"><input type="number" min="1" step="1" wire:model.blur="posPartialQty" class="w-20 rounded-lg border-slate-200 text-sm"><span class="text-xs text-slate-400">{{ $posEntryUnit }}</span></div></label>
                        </div>
                        @if ($partialInvalid)
                            <p class="mt-2 text-xs text-rose-600">Book fewer than your entry size so a runner is left. (This partial won't be saved.)</p>
                        @endif
                    @endif
                </div>

                <div class="mt-3 rounded-xl border border-slate-200 bg-white p-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Runner</p>
                    @if ($entryQty < 1)
                        <p class="mt-1 text-sm text-slate-400">Set an entry size above to plan a runner.</p>
                    @elseif ($posPartialOn && ! $partialInvalid && $runnerQty >= 1)
                        <p class="mt-1 text-sm text-slate-700">Keep <span class="font-semibold">{{ $runnerQty }} {{ $posEntryUnit }}</span> running until the strategy's exit signal (or session square-off).</p>
                    @else
                        <p class="mt-1 text-sm text-slate-700">All <span class="font-semibold">{{ $entryQty }} {{ $posEntryUnit }}</span> exit on the strategy's exit signal (or session square-off).</p>
                    @endif
                    <p class="mt-1 text-[11px] text-slate-400">M1 supports one partial target and a signal-based runner. More targets, ATR/trailing exits, and scale-in come later.</p>
                </div>

            @elseif ($step === 7)
                <h2 class="text-base font-semibold text-slate-900">Your expectations &amp; fingerprint</h2>

                <p class="mt-3 text-xs font-medium uppercase tracking-wide text-slate-400">What do you expect? (your numbers, not the engine's)</p>
                <div class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <label class="block"><span class="text-xs text-slate-500">Win rate %</span><input type="number" wire:model.blur="expWinRate" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                    <label class="block"><span class="text-xs text-slate-500">Profit factor</span><input type="number" step="0.1" wire:model.blur="expPf" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                    <label class="block"><span class="text-xs text-slate-500">Trades / month</span><input type="number" wire:model.blur="expMonthlyTrades" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                    <label class="block"><span class="text-xs text-slate-500">Drawdown %</span><input type="number" wire:model.blur="expDrawdown" class="mt-1 block w-full rounded-lg border-slate-200 text-sm"></label>
                </div>
                <p class="mt-1 text-[11px] text-slate-400">Holding: {{ $holding ?: '—' }} (set in the thesis). These are confronted with reality after the backtest.</p>

                <p class="mt-4 text-xs font-medium uppercase tracking-wide text-slate-400 {{ $hl('predicted') }}" @if ($highlight === 'predicted') data-hl @endif>If this loses money for 3 months, what will you blame?</p>
                <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                    @foreach (PredictedFailure::cases() as $c)
                        <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm hover:bg-slate-50">
                            <input type="radio" wire:model="predictedFailure" value="{{ $c->value }}" class="text-primary-600">{{ $c->label() }}
                        </label>
                    @endforeach
                </div>
                <p class="mt-3 text-[11px] text-slate-400">We'll later compare what you predicted with what actually killed it.</p>

            @elseif ($step === 8)
                <h2 class="text-base font-semibold text-slate-900">Final review — lock the study</h2>
                <p class="mt-1 text-sm text-slate-500">Locking freezes the thesis and creates the strategy. Confirm everything below, then lock from the rail →</p>

                @if ($attemptedLock && count($blockers))
                    <div class="mt-3 rounded-xl border border-rose-200 bg-rose-50 p-3">
                        <p class="text-sm font-semibold text-rose-700">Can't lock yet — finish these (click to fix):</p>
                        <ul class="mt-1.5 space-y-1">
                            @foreach ($blockers as $b)
                                <li>
                                    <button type="button" wire:click="focusBlocker({{ $b['step'] }}, '{{ $b['field'] }}')"
                                        class="flex w-full items-start gap-1.5 text-left text-xs font-medium text-rose-700 hover:text-rose-900">
                                        <span class="mt-1 h-1 w-1 shrink-0 rounded-full bg-rose-500"></span>
                                        <span class="underline underline-offset-2">{{ $b['message'] }} →</span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- Identity & scope --}}
                <dl class="mt-4 grid grid-cols-1 gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                    <div class="flex gap-2"><dt class="w-24 text-slate-400">Name</dt><dd class="font-medium text-slate-800">{{ $name ?: '—' }}</dd></div>
                    <div class="flex gap-2"><dt class="w-24 text-slate-400">Scope</dt><dd class="font-mono text-slate-700">{{ $instrument ?: '—' }} · {{ $timeframe }} · {{ $direction }}</dd></div>
                    <div class="flex gap-2"><dt class="w-24 text-slate-400">Source</dt><dd class="text-slate-700">{{ str_replace('_',' ', $source) }}</dd></div>
                    @if ($claimWinMin || $claimWinMax)
                        <div class="flex gap-2"><dt class="w-24 text-slate-400">Claim</dt><dd class="text-slate-700">win rate {{ $claimWinMin }}–{{ $claimWinMax }}%</dd></div>
                    @endif
                </dl>

                {{-- Rules in plain English (never JSON) --}}
                <div class="mt-4 rounded-xl border border-slate-200 bg-slate-50/60 p-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Rules</p>
                    @if ($narration)
                        <p class="mt-1 text-sm text-slate-700">{{ $narration->direction }}</p>
                        <p class="mt-1 text-xs text-slate-500">Enter ({{ $narration->entryMode }}): <span class="font-mono">{{ implode(' · ', $narration->entryLines) ?: '—' }}</span></p>
                        <p class="mt-0.5 text-xs text-slate-500">Exit: <span class="font-mono">{{ implode(' · ', $narration->exitLines) ?: '—' }}</span></p>
                    @else
                        <p class="mt-1 text-sm text-slate-400">No entry rules yet.</p>
                    @endif
                </div>

                {{-- Session rules — intraday clock constraints, in plain time --}}
                @php $sess = $rules['session'] ?? []; @endphp
                @if ($style === 'intraday' && (filled($sess['enterAfter'] ?? null) || filled($sess['noEntryAfter'] ?? null) || filled($sess['squareOffAt'] ?? null)))
                    <div class="mt-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Session rules</p>
                        <ul class="mt-1.5 space-y-1 text-sm text-slate-700">
                            @if (filled($sess['enterAfter'] ?? null))
                                <li class="flex items-center gap-2"><span class="text-emerald-600">✓</span> Enter after {{ $sess['enterAfter'] }}</li>
                            @endif
                            @if (filled($sess['noEntryAfter'] ?? null))
                                <li class="flex items-center gap-2"><span class="text-emerald-600">✓</span> No new entries after {{ $sess['noEntryAfter'] }}</li>
                            @endif
                            @if (filled($sess['squareOffAt'] ?? null))
                                <li class="flex items-center gap-2"><span class="text-emerald-600">✓</span> Square off at {{ $sess['squareOffAt'] }}</li>
                            @endif
                        </ul>
                    </div>
                @endif

                {{-- Position plan — entry size + scale-out --}}
                @if (filled($posEntryQty) && (int) $posEntryQty >= 1)
                    @php
                        $fEntry = (int) $posEntryQty;
                        $fPartial = (int) ($posPartialQty ?? 0);
                        $fPartialValid = $posPartialOn && $fPartial >= 1 && $fPartial < $fEntry && (float) $posPartialPoints > 0;
                        $fRunner = $fEntry - ($fPartialValid ? $fPartial : 0);
                    @endphp
                    <div class="mt-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3">
                        <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Position plan</p>
                        <ul class="mt-1.5 space-y-1 text-sm text-slate-700">
                            <li>Entry: <span class="font-semibold">{{ $fEntry }} {{ $posEntryUnit }}</span></li>
                            @if ($fPartialValid)
                                <li>Partial: <span class="font-semibold">{{ $fPartial }} {{ $posEntryUnit }}</span> @ +{{ rtrim(rtrim(number_format((float) $posPartialPoints, 1), '0'), '.') }} pts</li>
                            @endif
                            <li>Runner: <span class="font-semibold">{{ $fRunner }} {{ $posEntryUnit }}</span> · signal exit</li>
                        </ul>
                    </div>
                @endif

                {{-- Why I believe this works — the hypothesis being signed --}}
                <div class="mt-3 rounded-xl border-2 border-slate-300 bg-white p-4">
                    <p class="text-sm font-semibold text-slate-900">Why I believe this works</p>
                    <p class="text-[11px] text-slate-400">The hypothesis you're signing. Every line below is judged against reality after testing.</p>

                    <dl class="mt-3 space-y-1.5 text-sm">
                        <div class="flex gap-2"><dt class="w-40 shrink-0 text-slate-400">The edge (why)</dt><dd class="font-medium text-slate-800">{{ $edgeThesis ? ucwords(str_replace('_',' ',$edgeThesis)) : '—' }}</dd></div>
                        <div class="flex gap-2"><dt class="w-40 shrink-0 text-slate-400">Works in (where)</dt><dd class="text-slate-700">{{ implode(', ', array_map(fn($r)=>ucwords(str_replace('_',' ',$r)), $regimeWorks)) ?: '—' }} <span class="text-slate-400">· avoid {{ implode(', ', $regimeAvoid) ?: 'none' }}</span></dd></div>
                        <div class="flex gap-2"><dt class="w-40 shrink-0 text-slate-400">I'll kill it if</dt><dd class="text-slate-700">{{ collect([$failMaxDd ? 'DD > '.$failMaxDd.'%' : null, $failMinWin ? 'win < '.$failMinWin.'%' : null, $failMinPf ? 'PF < '.$failMinPf : null, $failBeatFd ? 'net < FD (~7%)' : null, $failMaxDev ? 'fwd≠backtest > '.$failMaxDev.'%' : null])->filter()->implode(' · ') ?: '—' }}</dd></div>
                        <div class="flex gap-2"><dt class="w-40 shrink-0 text-slate-400">Capital if it passes</dt><dd class="text-slate-700">{{ $capitalMode ? ucfirst(str_replace('_',' ',$capitalMode)) : '—' }} {{ $capitalAmount ? '· ₹'.number_format($capitalAmount) : '' }}{{ $capitalPct ? '· '.$capitalPct.'% of book' : '' }}</dd></div>
                    </dl>

                    <div class="mt-3 overflow-hidden rounded-lg border border-slate-200">
                        <div class="grid grid-cols-3 bg-slate-50 px-3 py-1.5 text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                            <span>I expect</span><span class="text-right">Expected</span><span class="text-right">Actual</span>
                        </div>
                        @foreach ([
                            ['Win rate', $expWinRate !== null ? $expWinRate.'%' : '—'],
                            ['Profit factor', $expPf ?? '—'],
                            ['Drawdown', $expDrawdown !== null ? $expDrawdown.'%' : '—'],
                            ['Trades / month', $expMonthlyTrades ?? '—'],
                            ['Holding period', $holding ?: '—'],
                            ['Confidence before evidence', $confidence !== null ? $confidence.'/10' : '—'],
                        ] as $row)
                            <div class="grid grid-cols-3 border-t border-slate-100 px-3 py-1.5 text-sm">
                                <span class="text-slate-600">{{ $row[0] }}</span>
                                <span class="text-right font-mono text-slate-800">{{ $row[1] }}</span>
                                <span class="text-right text-xs italic text-slate-400">{{ $row[0] === 'Confidence before evidence' ? 'confidence after: pending' : 'pending test' }}</span>
                            </div>
                        @endforeach
                    </div>
                    <p class="mt-2 text-[11px] text-slate-500">🔏 Locking signs this hypothesis. It is frozen — the evidence engine will fill the Actual column and tell you where you were right or wrong.</p>
                </div>

                {{-- Deployment readiness: lock ≠ deploy --}}
                <div class="mt-3 rounded-xl border border-amber-200 bg-amber-50/60 p-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-amber-700">Deployment readiness — lock does NOT mean deploy</p>
                    <ul class="mt-1.5 space-y-1 text-xs">
                        <li class="flex items-center justify-between"><span class="text-slate-600">Backtest completed</span><span class="font-medium text-slate-400">Not yet</span></li>
                        <li class="flex items-center justify-between"><span class="text-slate-600">Minimum trade count achieved</span><span class="font-medium text-slate-400">Not yet</span></li>
                        <li class="flex items-center justify-between"><span class="text-slate-600">Forward test completed</span><span class="font-medium text-slate-400">Not yet</span></li>
                        <li class="flex items-center justify-between"><span class="text-slate-600">Confidence tier</span>
                            <span @class(['font-medium','text-emerald-700'=>$confidenceTier->value==='high','text-amber-700'=>$confidenceTier->value==='medium','text-slate-500'=>$confidenceTier->value==='low'])>{{ $confidenceTier->label() }}</span></li>
                    </ul>
                    <p class="mt-1.5 text-[11px] text-amber-600">After lock: backtest it, then deploy forward only when the evidence earns it.</p>
                </div>
            @endif

            <div class="mt-5 flex items-center justify-between border-t border-slate-100 pt-4">
                <button type="button" wire:click="back" @disabled($step === 0) class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-50 disabled:opacity-40">Back</button>
                @if ($step < 8)
                    <button type="button" wire:click="next" class="rounded-lg bg-primary-600 px-4 py-1.5 text-sm font-semibold text-white hover:bg-primary-700">Next</button>
                @endif
            </div>
        </section>

        {{-- ============ Validation rail ============ --}}
        <aside class="space-y-4">
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Can I lock this yet?</h3>
                @if ($expressibility === null)
                    <p class="mt-2 text-sm text-slate-400">Add entry rules to validate.</p>
                @elseif ($expressibility->ok)
                    <p class="mt-2 flex items-center gap-1.5 text-sm font-medium text-emerald-700"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Rules are expressible</p>
                @else
                    <p class="mt-2 flex items-center gap-1.5 text-sm font-medium text-rose-700"><span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>DSL Gap</p>
                    <p class="mt-1 text-xs text-slate-500">{{ $expressibility->reason }} — cannot validate yet</p>
                @endif

                @if (count($blockers))
                    <ul class="mt-3 space-y-1.5">
                        @foreach ($blockers as $b)
                            <li>
                                <button type="button" wire:click="focusBlocker({{ $b['step'] }}, '{{ $b['field'] }}')"
                                    class="flex w-full items-start gap-1.5 text-left text-xs text-slate-600 hover:text-primary-700">
                                    <span class="mt-1 h-1 w-1 shrink-0 rounded-full bg-amber-400"></span>
                                    <span class="underline-offset-2 hover:underline">{{ $b['message'] }} <span class="text-primary-500">→</span></span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="mt-3 text-xs font-medium text-emerald-700">✓ Pillar 3 Law satisfied — ready to lock.</p>
                @endif

                <button type="button" wire:click="lock"
                    @class([
                        'mt-4 w-full rounded-lg px-4 py-2 text-sm font-semibold shadow-sm transition',
                        'bg-primary-600 text-white shadow-primary-600/20 hover:bg-primary-700' => $canLock,
                        'border border-slate-200 bg-slate-100 text-slate-500 hover:bg-slate-200' => ! $canLock,
                    ])>
                    {{ $canLock ? 'Lock & Backtest →' : 'Finish the study to lock' }}
                </button>
            </div>
            <p class="px-1 text-[11px] text-slate-400">Autosaved as a draft — you can leave and resume anytime.</p>
        </aside>
    </div>
</div>
