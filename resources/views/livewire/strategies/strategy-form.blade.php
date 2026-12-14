<div class="space-y-6">
    {{-- Page header + breadcrumb --}}
    <div>
        <nav class="flex items-center gap-2 text-xs text-slate-500">
            <a href="{{ route('strategies.index') }}" wire:navigate class="hover:text-slate-700">Strategies</a>
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
            <span class="font-medium text-slate-700">New strategy</span>
        </nav>
        <div class="mt-2 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">New journal strategy</h1>
                <p class="mt-1 max-w-xl text-sm text-slate-500">
                    A name to tag your journal trades with. Every execution stays linked to the version it ran under.
                </p>
                <p class="mt-2 max-w-xl rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    Rules typed here are free text and are never tested.@if (auth()->user()?->isSuperAdmin()) To test a strategy, add it in <a href="{{ route('system.lab-requests') }}" wire:navigate class="font-semibold underline">Ideas and rule drafts</a>.@endif
                </p>
            </div>
        </div>
    </div>

    <form wire:submit="save" autocomplete="off" class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        {{-- Main column --}}
        <div class="space-y-6 lg:col-span-2">
            {{-- Identity card --}}
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="border-b border-slate-100 px-6 py-4">
                    <div class="flex items-center gap-2">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M9 2a1 1 0 011-1h.01a1 1 0 011 1v1.07a7.002 7.002 0 015.93 5.93H17a1 1 0 110 2h-1.07a7.002 7.002 0 01-5.93 5.93V17a1 1 0 11-2 0v-1.07A7.002 7.002 0 013.07 10H2a1 1 0 110-2h1.07A7.002 7.002 0 019 3.07V2z"/></svg>
                        </span>
                        <div>
                            <h2 class="text-base font-semibold text-slate-900">Strategy</h2>
                            <p class="text-xs text-slate-500">Name and describe the approach</p>
                        </div>
                    </div>
                </header>

                <div class="space-y-5 px-6 py-5">
                    {{-- Name --}}
                    <div class="space-y-1.5">
                        <label for="name" class="flex items-center gap-1 text-sm font-medium text-slate-700">
                            Name <span class="text-rose-500">*</span>
                        </label>
                        <input
                            type="text"
                            id="name"
                            wire:model.blur="name"
                            maxlength="80"
                            placeholder="e.g. VWAP Pullback Long"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('name') border-rose-400 focus:border-rose-400 focus:ring-rose-400/30 @enderror"
                        />
                        @error('name') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    {{-- Description --}}
                    <div class="space-y-1.5">
                        <label for="description" class="text-sm font-medium text-slate-700">Description</label>
                        <textarea
                            id="description"
                            wire:model.blur="description"
                            rows="2"
                            maxlength="1000"
                            placeholder="One-liner: when does this strategy fire?"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('description') border-rose-400 @enderror"
                        ></textarea>
                        @error('description') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                </div>
            </section>

            {{-- Version 1 rules card --}}
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                    <div class="flex items-center gap-2">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600 ring-1 ring-emerald-100">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M3 5a2 2 0 012-2h10a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V5zm11 1h-3v3h3V6zM6 6h3v3H6V6zm5 5h-3v3h3v-3zm-5 0h3v3H6v-3z" clip-rule="evenodd"/></svg>
                        </span>
                        <div>
                            <h2 class="text-base font-semibold text-slate-900">Version 1 rules</h2>
                            <p class="text-xs text-slate-500">Capture how this version trades</p>
                        </div>
                    </div>
                    <span class="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-100">Active</span>
                </header>

                <div class="space-y-5 px-6 py-5">
                    {{-- Timeframe --}}
                    <div class="grid grid-cols-1 gap-5 sm:grid-cols-3">
                        <div class="space-y-1.5 sm:col-span-1">
                            <label for="timeframe" class="text-sm font-medium text-slate-700">Timeframe</label>
                            <input
                                type="text"
                                id="timeframe"
                                wire:model.blur="timeframe"
                                maxlength="8"
                                placeholder="5m, 1h, 1D"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 font-mono text-sm uppercase tracking-wide text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('timeframe') border-rose-400 @enderror"
                            />
                            @error('timeframe') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    {{-- Entry Rules --}}
                    <div class="space-y-1.5">
                        <label for="entry_rules" class="flex items-center gap-2 text-sm font-medium text-slate-700">
                            <span class="flex h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                            Entry rules
                        </label>
                        <textarea
                            id="entry_rules"
                            wire:model.blur="entry_rules"
                            rows="3"
                            maxlength="5000"
                            placeholder="When does this strategy enter? Setup conditions, triggers, confirmation…"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('entry_rules') border-rose-400 @enderror"
                        ></textarea>
                        @error('entry_rules') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    {{-- Exit Rules --}}
                    <div class="space-y-1.5">
                        <label for="exit_rules" class="flex items-center gap-2 text-sm font-medium text-slate-700">
                            <span class="flex h-1.5 w-1.5 rounded-full bg-rose-500"></span>
                            Exit rules
                        </label>
                        <textarea
                            id="exit_rules"
                            wire:model.blur="exit_rules"
                            rows="3"
                            maxlength="5000"
                            placeholder="When does this strategy exit? Targets, invalidations, time-based exits…"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('exit_rules') border-rose-400 @enderror"
                        ></textarea>
                        @error('exit_rules') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    {{-- Risk Rules --}}
                    <div class="space-y-1.5">
                        <label for="risk_rules" class="flex items-center gap-2 text-sm font-medium text-slate-700">
                            <span class="flex h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                            Risk rules
                        </label>
                        <textarea
                            id="risk_rules"
                            wire:model.blur="risk_rules"
                            rows="2"
                            maxlength="5000"
                            placeholder="Max risk per trade, position sizing, stop placement…"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('risk_rules') border-rose-400 @enderror"
                        ></textarea>
                        @error('risk_rules') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    {{-- Version Notes --}}
                    <div class="space-y-1.5">
                        <label for="version_notes" class="text-sm font-medium text-slate-700">Version notes</label>
                        <textarea
                            id="version_notes"
                            wire:model.blur="version_notes"
                            rows="2"
                            maxlength="1000"
                            placeholder="What's specific about this iteration of the rules?"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('version_notes') border-rose-400 @enderror"
                        ></textarea>
                        @error('version_notes') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                </div>

                <footer class="flex items-center justify-between gap-3 border-t border-slate-100 bg-slate-50/50 px-6 py-4">
                    <a href="{{ route('strategies.index') }}" wire:navigate class="text-sm font-medium text-slate-600 hover:text-slate-900">
                        Cancel
                    </a>
                    <button
                        type="submit"
                        wire:loading.attr="disabled"
                        wire:target="save"
                        class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-70"
                    >
                        <span wire:loading.remove wire:target="save" class="inline-flex items-center gap-2">
                            Create strategy
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                        </span>
                        <span wire:loading wire:target="save" class="inline-flex items-center gap-2">
                            <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                            </svg>
                            Creating…
                        </span>
                    </button>
                </footer>
            </section>
        </div>

        {{-- Side rail --}}
        <aside class="space-y-4 lg:col-span-1">
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/></svg>
                    </span>
                    <h3 class="text-sm font-semibold text-slate-900">How strategies work</h3>
                </div>
                <ul class="mt-3 space-y-3 text-sm leading-relaxed text-slate-600">
                    <li class="flex gap-2.5">
                        <span class="mt-1.5 inline-block h-1.5 w-1.5 shrink-0 rounded-full bg-primary-500"></span>
                        <span><strong class="text-slate-900">Strategies</strong> are reusable templates. Each new version captures rule changes — older executions stay tied to the version they ran under.</span>
                    </li>
                    <li class="flex gap-2.5">
                        <span class="mt-1.5 inline-block h-1.5 w-1.5 shrink-0 rounded-full bg-primary-500"></span>
                        <span><strong class="text-slate-900">Versioning</strong> is append-only. You publish v2, v3 etc. later — never edit the active version's rules in place.</span>
                    </li>
                    <li class="flex gap-2.5">
                        <span class="mt-1.5 inline-block h-1.5 w-1.5 shrink-0 rounded-full bg-primary-500"></span>
                        <span>Rules are markdown text for now. When the backtester arrives, structured rule grammar becomes optional.</span>
                    </li>
                </ul>
            </div>

            <div class="rounded-2xl border border-primary-100 bg-gradient-to-br from-primary-50 via-white to-white p-5">
                <div class="flex items-center gap-2 text-xs font-semibold text-primary-700">
                    <span class="h-2 w-2 rounded-full bg-primary-500"></span>
                    Pro tip
                </div>
                <p class="mt-2 text-sm leading-relaxed text-slate-600">
                    Be specific about <em>invalidation</em>. A strategy without a clear "I'm wrong if…" rule is just a hunch.
                </p>
            </div>
        </aside>
    </form>
</div>
