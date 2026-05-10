<div>
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <header class="flex items-center gap-2 border-b border-slate-100 px-6 py-4">
            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M13 7H7v6h6V7z"/><path fill-rule="evenodd" d="M7 2a1 1 0 012 0v1h2V2a1 1 0 112 0v1h2a2 2 0 012 2v2h1a1 1 0 110 2h-1v2h1a1 1 0 110 2h-1v2a2 2 0 01-2 2h-2v1a1 1 0 11-2 0v-1H9v1a1 1 0 11-2 0v-1H5a2 2 0 01-2-2v-2H2a1 1 0 110-2h1V9H2a1 1 0 010-2h1V5a2 2 0 012-2h2V2zM5 5h10v10H5V5z" clip-rule="evenodd"/></svg>
            </span>
            <div>
                <h3 class="text-base font-semibold text-slate-900">Open position</h3>
                <p class="text-xs text-slate-500">Fill the entry leg to flip status to OPEN</p>
            </div>
        </header>

        <form wire:submit="open" autocomplete="off">
            <div class="grid grid-cols-1 gap-5 px-6 py-5 md:grid-cols-3">
                <div class="space-y-1.5">
                    <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                        Quantity <span class="text-rose-500">*</span>
                    </label>
                    <input type="number" wire:model.blur="quantity" step="any" min="0" inputmode="decimal"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('quantity') border-rose-400 @enderror">
                    @error('quantity') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div class="space-y-1.5">
                    <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                        Entry price <span class="text-rose-500">*</span>
                    </label>
                    <input type="number" wire:model.blur="price" step="any" min="0" inputmode="decimal"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('price') border-rose-400 @enderror">
                    @error('price') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div class="space-y-1.5">
                    <label class="text-sm font-medium text-slate-700">Executed at</label>
                    <input type="datetime-local" wire:model.blur="executed_at"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 font-mono text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('executed_at') border-rose-400 @enderror">
                    @error('executed_at') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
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
                    <input type="text" wire:model.blur="notes" maxlength="255" placeholder="Fill quality, slippage…"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('notes') border-rose-400 @enderror">
                    @error('notes') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <footer class="flex flex-col-reverse items-stretch gap-3 border-t border-slate-100 bg-slate-50/50 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                <button type="button"
                    wire:click="cancelExecution"
                    wire:confirm="Cancel this planned execution? Use this if you never entered the position."
                    wire:loading.attr="disabled" wire:target="cancelExecution"
                    class="text-sm font-medium text-slate-500 hover:text-slate-700 disabled:opacity-70">
                    <span wire:loading.remove wire:target="cancelExecution">Cancel plan instead</span>
                    <span wire:loading wire:target="cancelExecution">Cancelling…</span>
                </button>
                <button type="submit" wire:loading.attr="disabled" wire:target="open"
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-70">
                    <span wire:loading.remove wire:target="open" class="inline-flex items-center gap-2">
                        Open position
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                    </span>
                    <span wire:loading wire:target="open" class="inline-flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                        </svg>
                        Opening…
                    </span>
                </button>
            </footer>
        </form>
    </section>
</div>
