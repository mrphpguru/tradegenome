<div>
    @if (! $expanded)
        <button type="button" wire:click="toggle"
            class="inline-flex w-full items-center justify-center gap-2 rounded-xl border border-dashed border-slate-300 bg-white px-4 py-3 text-sm font-semibold text-slate-700 transition hover:border-primary-300 hover:bg-primary-50/40 hover:text-primary-700 sm:w-auto">
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-primary-500"><path fill-rule="evenodd" d="M11.3 1.046A1 1 0 0112 2v5h4a1 1 0 01.82 1.573l-7 10A1 1 0 018 18v-5H4a1 1 0 01-.82-1.573l7-10a1 1 0 011.12-.38z" clip-rule="evenodd"/></svg>
            Log trade against this strategy
        </button>
    @else
        <section class="rounded-2xl border border-primary-100 bg-white shadow-sm ring-1 ring-primary-50">
            <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                <div class="flex items-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M11.3 1.046A1 1 0 0112 2v5h4a1 1 0 01.82 1.573l-7 10A1 1 0 018 18v-5H4a1 1 0 01-.82-1.573l7-10a1 1 0 011.12-.38z" clip-rule="evenodd"/></svg>
                    </span>
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Log a trade</h3>
                        <p class="text-xs text-slate-500">Quick capture against this strategy</p>
                    </div>
                </div>
                <button type="button" wire:click="toggle" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Close">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                </button>
            </header>

            <form wire:submit="logTrade" autocomplete="off">
                <div class="space-y-5 px-6 py-5">
                    <div class="grid grid-cols-1 gap-5 md:grid-cols-3">
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Symbol <span class="text-rose-500">*</span></label>
                            <input type="text" wire:model.blur="symbol" maxlength="32" autofocus placeholder="NG, RELIANCE…"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 font-mono text-sm uppercase tracking-wide text-slate-900 placeholder:normal-case placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('symbol') border-rose-400 @enderror">
                            @error('symbol') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>

                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Direction <span class="text-rose-500">*</span></label>
                            <div class="inline-flex w-full rounded-xl border border-slate-200 bg-slate-50 p-1">
                                @foreach ($directions as $d)
                                    @php
                                        $isActive = $direction === $d->value;
                                        $activeCls = $d->value === 'long'
                                            ? 'bg-emerald-600 text-white shadow-sm shadow-emerald-600/30'
                                            : 'bg-rose-600 text-white shadow-sm shadow-rose-600/30';
                                    @endphp
                                    <label class="flex flex-1 cursor-pointer items-center justify-center rounded-lg px-3 py-1.5 text-xs font-semibold uppercase tracking-wider transition {{ $isActive ? $activeCls : 'text-slate-600 hover:text-slate-900' }}">
                                        <input type="radio" wire:model.live="direction" value="{{ $d->value }}" class="sr-only">
                                        {{ $d->value }}
                                    </label>
                                @endforeach
                            </div>
                            @error('direction') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>

                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Quantity <span class="text-rose-500">*</span></label>
                            <input type="number" wire:model.blur="quantity" step="any" min="0" inputmode="decimal" placeholder="0"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('quantity') border-rose-400 @enderror">
                            @error('quantity') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-5 md:grid-cols-3">
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Entry price <span class="text-rose-500">*</span></label>
                            <input type="number" wire:model.blur="entry_price" step="any" min="0" inputmode="decimal" placeholder="0.00"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('entry_price') border-rose-400 @enderror">
                            @error('entry_price') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>Stop loss</label>
                            <input type="number" wire:model.blur="stop_loss" step="any" min="0" inputmode="decimal" placeholder="0.00"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('stop_loss') border-rose-400 @enderror">
                            @error('stop_loss') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Take profit</label>
                            <input type="number" wire:model.blur="take_profit" step="any" min="0" inputmode="decimal" placeholder="0.00"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('take_profit') border-rose-400 @enderror">
                            @error('take_profit') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-sm font-medium text-slate-700">Notes</label>
                        <input type="text" wire:model.blur="notes" maxlength="2000" placeholder="Why this entry? Quick context…"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('notes') border-rose-400 @enderror">
                        @error('notes') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    {{-- Advanced --}}
                    <div>
                        <button type="button" wire:click="toggleAdvanced" class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-500 hover:text-slate-700">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 transition {{ $advanced ? 'rotate-90' : '' }}"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                            Advanced (market, session, regime, plan-only)
                        </button>
                        @if ($advanced)
                            <div class="mt-3 space-y-4 rounded-xl border border-slate-100 bg-slate-50/60 p-4">
                                <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
                                    <div class="space-y-1.5">
                                        <label class="text-xs font-medium text-slate-600">Market</label>
                                        <select wire:model="market" class="block w-full rounded-lg border-slate-200 bg-white py-1.5 pl-2.5 pr-8 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
                                            @foreach ($markets as $m)<option value="{{ $m->value }}">{{ strtoupper($m->value) }}</option>@endforeach
                                        </select>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label class="text-xs font-medium text-slate-600">Environment</label>
                                        <select wire:model="execution_environment" class="block w-full rounded-lg border-slate-200 bg-white py-1.5 pl-2.5 pr-8 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
                                            @foreach ($envs as $env)<option value="{{ $env->value }}">{{ $env->label() }}</option>@endforeach
                                        </select>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label class="text-xs font-medium text-slate-600">Session</label>
                                        <select wire:model="session_type" class="block w-full rounded-lg border-slate-200 bg-white py-1.5 pl-2.5 pr-8 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
                                            <option value="">—</option>
                                            @foreach ($sessions as $s)<option value="{{ $s->value }}">{{ $s->label() }}</option>@endforeach
                                        </select>
                                    </div>
                                    <div class="space-y-1.5">
                                        <label class="text-xs font-medium text-slate-600">Market regime</label>
                                        <select wire:model="market_regime" class="block w-full rounded-lg border-slate-200 bg-white py-1.5 pl-2.5 pr-8 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
                                            <option value="">—</option>
                                            @foreach ($regimes as $r)<option value="{{ $r->value }}">{{ $r->label() }}</option>@endforeach
                                        </select>
                                    </div>
                                </div>
                                <label for="plan_only" class="flex items-start gap-2.5 text-xs text-slate-600">
                                    <input type="checkbox" wire:model="plan_only" id="plan_only" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-primary-600 focus:ring-primary-500">
                                    <span>Save as plan only — don't open the position yet (use this when setting up a watch trade in advance)</span>
                                </label>
                            </div>
                        @endif
                    </div>
                </div>

                <footer class="flex flex-col-reverse items-stretch gap-3 border-t border-slate-100 bg-slate-50/50 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <button type="button" wire:click="toggle" class="text-sm font-medium text-slate-500 hover:text-slate-700">Cancel</button>
                    <button type="submit" wire:loading.attr="disabled" wire:target="logTrade"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-70">
                        <span wire:loading.remove wire:target="logTrade" class="inline-flex items-center gap-2">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M11.3 1.046A1 1 0 0112 2v5h4a1 1 0 01.82 1.573l-7 10A1 1 0 018 18v-5H4a1 1 0 01-.82-1.573l7-10a1 1 0 011.12-.38z" clip-rule="evenodd"/></svg>
                            {{ $plan_only ? 'Save plan' : 'Log trade' }}
                        </span>
                        <span wire:loading wire:target="logTrade" class="inline-flex items-center gap-2">
                            <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                            </svg>
                            Saving…
                        </span>
                    </button>
                </footer>
            </form>
        </section>
    @endif
</div>
