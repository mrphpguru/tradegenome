<div>
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <header class="flex items-center gap-2 border-b border-slate-100 px-6 py-4">
            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-rose-50 text-rose-600 ring-1 ring-rose-100">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M3 10a7 7 0 1114 0 7 7 0 01-14 0zm7-3a1 1 0 011 1v3a1 1 0 11-2 0V8a1 1 0 011-1zm0 8a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd"/></svg>
            </span>
            <div>
                <h3 class="text-base font-semibold text-slate-900">Close position</h3>
                <p class="text-xs text-slate-500">P&amp;L is computed from quantity, entry & exit price</p>
            </div>
        </header>

        <form wire:submit="close" autocomplete="off">
            <div class="grid grid-cols-1 gap-5 px-6 py-5 md:grid-cols-2">
                <div class="space-y-1.5">
                    <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Exit price <span class="text-rose-500">*</span></label>
                    <input type="number" wire:model.blur="exit_price" step="any" min="0" inputmode="decimal" placeholder="0.00" autofocus
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('exit_price') border-rose-400 @enderror">
                    @error('exit_price') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div class="space-y-1.5">
                    <label class="text-sm font-medium text-slate-700">Closed at</label>
                    <input type="datetime-local" wire:model.blur="closed_at"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 font-mono text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('closed_at') border-rose-400 @enderror">
                    @error('closed_at') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <footer class="flex flex-col-reverse items-stretch gap-3 border-t border-slate-100 bg-slate-50/50 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                <button type="button" wire:click="cancelTrade"
                    wire:confirm="Mark this trade as cancelled? Use this when the position was never actually executed."
                    wire:loading.attr="disabled" wire:target="cancelTrade"
                    class="text-sm font-medium text-slate-500 hover:text-slate-700 disabled:opacity-70">
                    <span wire:loading.remove wire:target="cancelTrade">Cancel trade instead</span>
                    <span wire:loading wire:target="cancelTrade">Cancelling…</span>
                </button>
                <button type="submit" wire:loading.attr="disabled" wire:target="close"
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-70">
                    <span wire:loading.remove wire:target="close">Close position</span>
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
