<div>
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <header class="flex items-center gap-2 border-b border-slate-100 px-5 py-4">
            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600 ring-1 ring-emerald-100">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M3 5a2 2 0 012-2h10a2 2 0 012 2v10a2 2 0 01-2 2H5a2 2 0 01-2-2V5zm11 1H6v3h8V6zm-8 5h8v3H6v-3z" clip-rule="evenodd"/></svg>
            </span>
            <h3 class="text-sm font-semibold text-slate-900">Publish new version</h3>
        </header>

        <form wire:submit="publish" autocomplete="off">
            <div class="space-y-5 px-5 py-5">
                <p class="rounded-xl bg-slate-50 px-4 py-3 text-xs leading-relaxed text-slate-600">
                    Publishing deactivates the current active version. Existing executions remain bound to whichever version they ran under.
                </p>

                <div class="space-y-1.5">
                    <label class="text-sm font-medium text-slate-700">Timeframe</label>
                    <input type="text" wire:model.blur="timeframe" maxlength="8" placeholder="5m, 1h, 1D"
                        class="block w-full max-w-[12rem] rounded-xl border-slate-200 bg-white px-3.5 py-2.5 font-mono text-sm uppercase tracking-wide text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('timeframe') border-rose-400 @enderror">
                    @error('timeframe') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>

                <div class="space-y-1.5">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                        Entry rules
                    </label>
                    <textarea wire:model.blur="entry_rules" rows="3" maxlength="5000"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('entry_rules') border-rose-400 @enderror"></textarea>
                </div>

                <div class="space-y-1.5">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                        <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>
                        Exit rules
                    </label>
                    <textarea wire:model.blur="exit_rules" rows="3" maxlength="5000"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('exit_rules') border-rose-400 @enderror"></textarea>
                </div>

                <div class="space-y-1.5">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                        <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                        Risk rules
                    </label>
                    <textarea wire:model.blur="risk_rules" rows="2" maxlength="5000"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('risk_rules') border-rose-400 @enderror"></textarea>
                </div>

                <div class="space-y-1.5">
                    <label class="text-sm font-medium text-slate-700">What's different about this version?</label>
                    <textarea wire:model.blur="notes" rows="2" maxlength="1000"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('notes') border-rose-400 @enderror"></textarea>
                </div>
            </div>

            <footer class="flex items-center justify-end border-t border-slate-100 bg-slate-50/50 px-5 py-4">
                <button type="submit" wire:loading.attr="disabled" wire:target="publish"
                    class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-70">
                    <span wire:loading.remove wire:target="publish">Publish new version</span>
                    <span wire:loading wire:target="publish" class="inline-flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                        </svg>
                        Publishing…
                    </span>
                </button>
            </footer>
        </form>
    </section>
</div>
