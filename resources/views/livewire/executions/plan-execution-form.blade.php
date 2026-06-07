<div class="space-y-6">
    {{-- Page header --}}
    <div>
        <nav class="flex items-center gap-2 text-xs text-slate-500">
            <a href="{{ route('executions.index') }}" wire:navigate class="hover:text-slate-700">Executions</a>
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
            <span class="font-medium text-slate-700">Plan execution</span>
        </nav>
        <div class="mt-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Plan a new execution</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">
                Capture your intent before the market opens. Once you fill the entry leg, the position becomes live.
            </p>
        </div>
    </div>

    @if ($strategies->isEmpty())
        <div class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <x-empty-state
                title="You need a strategy first"
                description="Executions must run against a strategy version. Create one to start planning trades."
            >
                <x-slot name="icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-6 w-6">
                        <path d="M3.75 18.75 9 13.5l3 3 7.5-7.5M14.25 9h5.25v5.25"/>
                    </svg>
                </x-slot>
                <x-slot name="action">
                    <a href="{{ route('strategies.create') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700">
                        Create your first strategy
                    </a>
                </x-slot>
            </x-empty-state>
        </div>
    @else
        <form wire:submit="plan" autocomplete="off" class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <div class="space-y-6 lg:col-span-2">
                {{-- Setup --}}
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center gap-2 border-b border-slate-100 px-6 py-4">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M9 2a1 1 0 011-1h.01a1 1 0 011 1v1.07a7.002 7.002 0 015.93 5.93H17a1 1 0 110 2h-1.07a7.002 7.002 0 01-5.93 5.93V17a1 1 0 11-2 0v-1.07A7.002 7.002 0 013.07 10H2a1 1 0 110-2h1.07A7.002 7.002 0 019 3.07V2z"/></svg>
                        </span>
                        <div>
                            <h2 class="text-base font-semibold text-slate-900">Setup</h2>
                            <p class="text-xs text-slate-500">Strategy, instrument, and direction</p>
                        </div>
                    </header>

                    <div class="space-y-5 px-6 py-5">
                        {{-- Trade plan (from this morning's preparation) --}}
                        @if ($tradePlans->isNotEmpty())
                            <div class="space-y-1.5">
                                <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                                    Trade plan
                                    <span class="text-[11px] font-normal text-slate-400">— link this to a plan you wrote</span>
                                </label>
                                <select
                                    wire:model.live="trade_plan_id"
                                    class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30"
                                >
                                    <option value="">No plan — standalone execution</option>
                                    @foreach ($tradePlans as $tp)
                                        <option value="{{ $tp->id }}">
                                            {{ $tp->symbol }}@if ($tp->bias) · {{ $tp->bias->label() }}@endif
                                            @if ($tp->dailyPreparation) · {{ $tp->dailyPreparation->prep_date?->format('d M') }}@endif
                                        </option>
                                    @endforeach
                                </select>
                                @if ($trade_plan_id)
                                    <p class="text-[11px] text-emerald-600">Instrument, strategy and levels prefilled from the plan — adjust as needed.</p>
                                @endif
                            </div>
                        @endif

                        {{-- Strategy --}}
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                                Strategy version <span class="text-rose-500">*</span>
                            </label>
                            <select
                                wire:model="strategy_version_id"
                                class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('strategy_version_id') border-rose-400 @enderror"
                            >
                                <option value="">Select strategy &amp; active version</option>
                                @foreach ($strategies as $strategy)
                                    @php $active = $strategy->versions->firstWhere('is_active', true); @endphp
                                    @if ($active)
                                        <option value="{{ $active->id }}">{{ $strategy->name }} — v{{ $active->version_number }}</option>
                                    @endif
                                @endforeach
                            </select>
                            @error('strategy_version_id') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>

                        {{-- Symbol + Market --}}
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div class="space-y-1.5">
                                <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                                    Symbol <span class="text-rose-500">*</span>
                                </label>
                                <input
                                    type="text"
                                    wire:model.blur="symbol"
                                    maxlength="32"
                                    placeholder="RELIANCE, BTCUSDT…"
                                    class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 font-mono text-sm uppercase tracking-wide text-slate-900 placeholder:text-slate-400 placeholder:normal-case shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('symbol') border-rose-400 @enderror"
                                />
                                @error('symbol') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                            </div>
                            <div class="space-y-1.5">
                                <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                                    Market <span class="text-rose-500">*</span>
                                </label>
                                <select wire:model="market" class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('market') border-rose-400 @enderror">
                                    <option value="">Select market</option>
                                    @foreach ($markets as $m)
                                        <option value="{{ $m->value }}">{{ strtoupper($m->value) }}</option>
                                    @endforeach
                                </select>
                                @error('market') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                            </div>
                        </div>

                        {{-- Direction + Environment --}}
                        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                            <div class="space-y-1.5">
                                <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                                    Direction <span class="text-rose-500">*</span>
                                </label>
                                <div class="inline-flex w-full max-w-xs rounded-xl border border-slate-200 bg-slate-50 p-1">
                                    @foreach ($directions as $d)
                                        @php
                                            $isActive = $direction === $d->value;
                                            $activeCls = $d->value === 'long'
                                                ? 'bg-emerald-600 text-white shadow-sm shadow-emerald-600/30'
                                                : 'bg-rose-600 text-white shadow-sm shadow-rose-600/30';
                                        @endphp
                                        <label class="flex flex-1 cursor-pointer items-center justify-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold uppercase tracking-wider transition {{ $isActive ? $activeCls : 'text-slate-600 hover:text-slate-900' }}">
                                            <input type="radio" wire:model.live="direction" value="{{ $d->value }}" class="sr-only">
                                            @if ($d->value === 'long')
                                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M12 7a1 1 0 110-2h5a1 1 0 011 1v5a1 1 0 11-2 0V8.414l-4.293 4.293a1 1 0 01-1.414 0L8 10.414l-4.293 4.293a1 1 0 01-1.414-1.414l5-5a1 1 0 011.414 0L11 10.586 14.586 7H12z" clip-rule="evenodd"/></svg>
                                            @else
                                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M12 13a1 1 0 100 2h5a1 1 0 001-1v-5a1 1 0 10-2 0v2.586l-4.293-4.293a1 1 0 00-1.414 0L8 9.586 3.707 5.293a1 1 0 00-1.414 1.414l5 5a1 1 0 001.414 0L11 9.414 14.586 13H12z" clip-rule="evenodd"/></svg>
                                            @endif
                                            {{ $d->value }}
                                        </label>
                                    @endforeach
                                </div>
                                @error('direction') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                            </div>
                            <div class="space-y-1.5">
                                <label class="text-sm font-medium text-slate-700">Environment</label>
                                <select wire:model="execution_environment" class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
                                    @foreach ($envs as $env)
                                        <option value="{{ $env->value }}">{{ $env->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                </section>

                {{-- Context --}}
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                        <div class="flex items-center gap-2">
                            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-amber-50 text-amber-600 ring-1 ring-amber-100">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm0 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm0 4a1 1 0 011-1h6a1 1 0 110 2H4a1 1 0 01-1-1z"/></svg>
                            </span>
                            <div>
                                <h2 class="text-base font-semibold text-slate-900">Context</h2>
                                <p class="text-xs text-slate-500">Useful for filtering & analytics</p>
                            </div>
                        </div>
                        <span class="text-[11px] font-medium uppercase tracking-wider text-slate-400">Optional</span>
                    </header>

                    <div class="grid grid-cols-1 gap-5 px-6 py-5 md:grid-cols-2">
                        <div class="space-y-1.5">
                            <label class="text-sm font-medium text-slate-700">Session type</label>
                            <select wire:model="session_type" class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
                                <option value="">—</option>
                                @foreach ($sessions as $s)
                                    <option value="{{ $s->value }}">{{ $s->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="space-y-1.5">
                            <label class="text-sm font-medium text-slate-700">Market regime</label>
                            <select wire:model="market_regime" class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
                                <option value="">—</option>
                                @foreach ($regimes as $r)
                                    <option value="{{ $r->value }}">{{ $r->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </section>

                {{-- Plan --}}
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                        <div class="flex items-center gap-2">
                            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600 ring-1 ring-emerald-100">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm.75-13a.75.75 0 00-1.5 0v5c0 .414.336.75.75.75h4a.75.75 0 000-1.5h-3.25V5z" clip-rule="evenodd"/></svg>
                            </span>
                            <div>
                                <h2 class="text-base font-semibold text-slate-900">Plan</h2>
                                <p class="text-xs text-slate-500">Required for R-multiple calculation</p>
                            </div>
                        </div>
                        <span class="text-[11px] font-medium uppercase tracking-wider text-slate-400">Optional</span>
                    </header>

                    <div class="grid grid-cols-1 gap-5 px-6 py-5 md:grid-cols-2">
                        @foreach ([
                            ['key' => 'planned_quantity', 'label' => 'Planned quantity', 'placeholder' => '0',    'hint' => null],
                            ['key' => 'planned_entry',    'label' => 'Planned entry',    'placeholder' => '0.00', 'hint' => 'Where you intend to enter'],
                            ['key' => 'planned_stop',     'label' => 'Planned stop',     'placeholder' => '0.00', 'hint' => 'Invalidation level'],
                            ['key' => 'planned_target',   'label' => 'Planned target',   'placeholder' => '0.00', 'hint' => 'First profit objective'],
                        ] as $f)
                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between">
                                    <label class="text-sm font-medium text-slate-700">{{ $f['label'] }}</label>
                                    @if ($f['hint'])
                                        <span class="text-[11px] text-slate-400">{{ $f['hint'] }}</span>
                                    @endif
                                </div>
                                <input
                                    type="number"
                                    wire:model.blur="{{ $f['key'] }}"
                                    step="any"
                                    min="0"
                                    inputmode="decimal"
                                    placeholder="{{ $f['placeholder'] }}"
                                    class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error($f['key']) border-rose-400 @enderror"
                                />
                                @error($f['key']) <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                    </div>

                    <footer class="flex items-center justify-between gap-3 border-t border-slate-100 bg-slate-50/50 px-6 py-4">
                        <a href="{{ route('executions.index') }}" wire:navigate class="text-sm font-medium text-slate-600 hover:text-slate-900">
                            Cancel
                        </a>
                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="plan"
                            class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-70"
                        >
                            <span wire:loading.remove wire:target="plan" class="inline-flex items-center gap-2">
                                Plan execution
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                            </span>
                            <span wire:loading wire:target="plan" class="inline-flex items-center gap-2">
                                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                                </svg>
                                Saving…
                            </span>
                        </button>
                    </footer>
                </section>
            </div>

            {{-- Side rail --}}
            <aside class="space-y-4">
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-center gap-2">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/></svg>
                        </span>
                        <h3 class="text-sm font-semibold text-slate-900">Lifecycle</h3>
                    </div>

                    <ol class="mt-4 space-y-4 text-sm leading-relaxed text-slate-600">
                        <li class="flex gap-3">
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-amber-50 text-xs font-semibold text-amber-700 ring-1 ring-amber-100">1</span>
                            <span><strong class="text-slate-900">Plan</strong> — record your intent before the market opens. No live position yet.</span>
                        </li>
                        <li class="flex gap-3">
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-primary-50 text-xs font-semibold text-primary-700 ring-1 ring-primary-100">2</span>
                            <span><strong class="text-slate-900">Open</strong> — fill the entry leg. Status flips to OPEN.</span>
                        </li>
                        <li class="flex gap-3">
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-emerald-50 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-100">3</span>
                            <span><strong class="text-slate-900">Close</strong> — exit, stop, or target. Realized P&amp;L is computed automatically across all legs.</span>
                        </li>
                    </ol>

                    <p class="mt-4 border-t border-slate-100 pt-4 text-xs leading-relaxed text-slate-500">
                        If you never enter the market, <strong class="text-slate-700">cancel</strong> from planned. If you walk away mid-trade, <strong class="text-slate-700">abandon</strong> from open.
                    </p>
                </div>
            </aside>
        </form>
    @endif
</div>
