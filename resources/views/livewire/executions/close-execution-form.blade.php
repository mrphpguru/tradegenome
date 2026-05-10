<div>
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <header class="flex items-center gap-2 border-b border-slate-100 px-6 py-4">
            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-rose-50 text-rose-600 ring-1 ring-rose-100">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M3 10a7 7 0 1114 0 7 7 0 01-14 0zm7-3a1 1 0 011 1v3a1 1 0 11-2 0V8a1 1 0 011-1zm0 8a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd"/></svg>
            </span>
            <div>
                <h3 class="text-base font-semibold text-slate-900">Close position</h3>
                <p class="text-xs text-slate-500">Realized P&amp;L is computed across all legs</p>
            </div>
        </header>

        <form wire:submit="close" autocomplete="off">
            <div class="grid grid-cols-1 gap-5 px-6 py-5 md:grid-cols-3">
                <div class="space-y-1.5">
                    <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                        Exit price <span class="text-rose-500">*</span>
                    </label>
                    <input type="number" wire:model.blur="price" step="any" min="0" inputmode="decimal"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('price') border-rose-400 @enderror">
                    @error('price') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div class="space-y-1.5">
                    <label class="text-sm font-medium text-slate-700">Closed at</label>
                    <input type="datetime-local" wire:model.blur="executed_at"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 font-mono text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('executed_at') border-rose-400 @enderror">
                    @error('executed_at') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div class="space-y-1.5">
                    <label class="text-sm font-medium text-slate-700">Reason</label>
                    <select wire:model="kind"
                        class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('kind') border-rose-400 @enderror">
                        <option value="exit">Manual exit</option>
                        <option value="stop">Stop loss hit</option>
                        <option value="target">Target hit</option>
                    </select>
                    @error('kind') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="grid grid-cols-1 gap-5 px-6 pb-5 md:grid-cols-3">
                <div class="space-y-1.5">
                    <label class="text-sm font-medium text-slate-700">Fees</label>
                    <input type="number" wire:model.blur="fees" step="any" min="0" inputmode="decimal" placeholder="0"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('fees') border-rose-400 @enderror">
                    @error('fees') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div class="space-y-1.5 md:col-span-2">
                    <label class="text-sm font-medium text-slate-700">Notes</label>
                    <input type="text" wire:model.blur="notes" maxlength="255"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('notes') border-rose-400 @enderror">
                    @error('notes') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <p class="px-6 pb-4 text-xs text-slate-500">
                R-multiple is calculated against the planned stop. Make sure the plan was set when this execution was opened.
            </p>

            <footer class="flex flex-col-reverse items-stretch gap-3 border-t border-slate-100 bg-slate-50/50 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                <button type="button"
                    wire:click="abandonExecution"
                    wire:confirm="Abandon this open execution? Records the position as abandoned without an exit leg — P&L will not be computed."
                    wire:loading.attr="disabled" wire:target="abandonExecution"
                    class="text-sm font-medium text-slate-500 hover:text-slate-700 disabled:opacity-70">
                    <span wire:loading.remove wire:target="abandonExecution">Abandon instead</span>
                    <span wire:loading wire:target="abandonExecution">Abandoning…</span>
                </button>
                <button type="submit" wire:loading.attr="disabled" wire:target="close"
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-70">
                    <span wire:loading.remove wire:target="close" class="inline-flex items-center gap-2">
                        Close position
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414L9.414 14H17a1 1 0 110 2H7a1 1 0 01-1-1V5a1 1 0 112 0v7.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>
                    </span>
                    <span wire:loading wire:target="close" class="inline-flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                        </svg>
                        Closing…
                    </span>
                </button>
            </footer>
        </form>
    </section>
</div>
