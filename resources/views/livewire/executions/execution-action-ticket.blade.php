<div>
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <header class="flex items-center justify-between gap-3 border-b border-slate-100 px-5 py-3">
            <div class="flex items-center gap-2">
                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-900 text-white">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3 4a1 1 0 011-1h2a1 1 0 010 2H4a1 1 0 01-1-1zm5 0a1 1 0 011-1h7a1 1 0 110 2H9a1 1 0 01-1-1zM3 9a1 1 0 011-1h7a1 1 0 110 2H4a1 1 0 01-1-1zm10 0a1 1 0 011-1h2a1 1 0 110 2h-2a1 1 0 01-1-1zM3 14a1 1 0 011-1h2a1 1 0 110 2H4a1 1 0 01-1-1zm5 0a1 1 0 011-1h7a1 1 0 110 2H9a1 1 0 01-1-1z"/></svg>
                </span>
                <div>
                    <h3 class="text-sm font-semibold text-slate-900">Action ticket</h3>
                    <p class="text-xs text-slate-500">Set qty &amp; price once, then pick the verb. Close Remaining ignores qty.</p>
                </div>
            </div>
            <span class="hidden sm:inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-100">
                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span> Live
            </span>
        </header>

        <form autocomplete="off" wire:submit.prevent>
            {{-- Inputs row --}}
            <div class="grid grid-cols-2 gap-3 px-5 py-4 sm:grid-cols-5">
                <div class="space-y-1">
                    <label class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Qty</label>
                    <input type="number" wire:model.blur="quantity" step="any" min="0" inputmode="decimal" placeholder="0.0"
                        class="block w-full rounded-lg border-slate-200 bg-white px-3 py-2.5 text-right font-mono text-base tabular-nums text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('quantity') border-rose-400 @enderror">
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Price <span class="text-rose-500">*</span></label>
                    <input type="number" wire:model.blur="price" step="any" min="0" inputmode="decimal" placeholder="0.0"
                        class="block w-full rounded-lg border-slate-200 bg-white px-3 py-2.5 text-right font-mono text-base tabular-nums text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('price') border-rose-400 @enderror">
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Time</label>
                    <input type="datetime-local" wire:model.blur="executed_at"
                        class="block w-full rounded-lg border-slate-200 bg-white px-3 py-2.5 font-mono text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('executed_at') border-rose-400 @enderror">
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Fees</label>
                    <input type="number" wire:model.blur="fees" step="any" min="0" inputmode="decimal" placeholder="0"
                        class="block w-full rounded-lg border-slate-200 bg-white px-3 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('fees') border-rose-400 @enderror">
                </div>
                <div class="col-span-2 space-y-1 sm:col-span-1">
                    <label class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Note</label>
                    <input type="text" wire:model.blur="notes" maxlength="255" placeholder="Optional"
                        class="block w-full rounded-lg border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('notes') border-rose-400 @enderror">
                </div>
            </div>

            {{-- Validation errors --}}
            @if ($errors->any())
                <div class="mx-5 mb-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                    @foreach ($errors->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif

            {{-- Verb buttons --}}
            <div class="flex flex-col gap-2 border-t border-slate-100 bg-slate-50/60 px-5 py-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex flex-col gap-2 sm:flex-row">
                    <button type="button" wire:click="scaleIn" wire:loading.attr="disabled" wire:target="scaleIn"
                        class="inline-flex min-h-[44px] items-center justify-center gap-1.5 rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-70 sm:min-h-0">
                        <span class="text-base font-bold leading-none">＋</span>
                        <span wire:loading.remove wire:target="scaleIn">Scale In</span>
                        <span wire:loading wire:target="scaleIn">Saving…</span>
                    </button>
                    <button type="button" wire:click="partialExit" wire:loading.attr="disabled" wire:target="partialExit"
                        class="inline-flex min-h-[44px] items-center justify-center gap-1.5 rounded-lg bg-amber-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-amber-700 disabled:cursor-not-allowed disabled:opacity-70 sm:min-h-0">
                        <span class="text-base font-bold leading-none">−</span>
                        <span wire:loading.remove wire:target="partialExit">Partial Exit</span>
                        <span wire:loading wire:target="partialExit">Saving…</span>
                    </button>
                    <button type="button" wire:click="closeRemaining" wire:loading.attr="disabled" wire:target="closeRemaining"
                        wire:confirm="Close all remaining open quantity at this price?"
                        class="inline-flex min-h-[44px] items-center justify-center gap-1.5 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-70 sm:min-h-0">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path d="M5 4h10v12H5z"/></svg>
                        <span wire:loading.remove wire:target="closeRemaining">
                            Close Remaining @if ($openQuantityHint !== '')<span class="ml-1 rounded bg-white/15 px-1.5 py-0.5 text-[10px] font-mono tabular-nums">{{ $openQuantityHint }}</span>@endif
                        </span>
                        <span wire:loading wire:target="closeRemaining">Closing…</span>
                    </button>
                </div>
                <button type="button" wire:click="abandonExecution"
                    wire:confirm="Abandon this open execution? It will be recorded as abandoned with no exit leg — P&L is not computed."
                    wire:loading.attr="disabled" wire:target="abandonExecution"
                    class="text-xs font-medium text-slate-500 hover:text-rose-600 disabled:opacity-70">
                    <span wire:loading.remove wire:target="abandonExecution">Abandon instead</span>
                    <span wire:loading wire:target="abandonExecution">Abandoning…</span>
                </button>
            </div>
        </form>
    </section>
</div>
