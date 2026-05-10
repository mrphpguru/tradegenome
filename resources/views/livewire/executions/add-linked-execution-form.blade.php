<div>
    @if (! $expanded)
        <button type="button" wire:click="toggle"
            class="inline-flex items-center gap-2 rounded-xl border border-dashed border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:border-primary-300 hover:bg-primary-50/40 hover:text-primary-700">
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400">
                <path fill-rule="evenodd" d="M9 9V5a3 3 0 116 0v4h.5A1.5 1.5 0 0117 10.5v6A1.5 1.5 0 0115.5 18H4.5A1.5 1.5 0 013 16.5v-6A1.5 1.5 0 014.5 9H9zm0 0h2V5a1 1 0 10-2 0v4z" clip-rule="evenodd"/>
            </svg>
            Add linked position
        </button>
    @else
        <section class="rounded-2xl border border-primary-100 bg-white shadow-sm ring-1 ring-primary-50">
            <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                <div class="flex items-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M12.586 4.586a2 2 0 112.828 2.828l-3 3a2 2 0 01-2.828 0 1 1 0 00-1.414 1.414 4 4 0 005.656 0l3-3a4 4 0 00-5.656-5.656l-1.5 1.5a1 1 0 101.414 1.414l1.5-1.5zm-5 5a2 2 0 012.828 0 1 1 0 101.414-1.414 4 4 0 00-5.656 0l-3 3a4 4 0 105.656 5.656l1.5-1.5a1 1 0 10-1.414-1.414l-1.5 1.5a2 2 0 11-2.828-2.828l3-3z" clip-rule="evenodd"/></svg>
                    </span>
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Add linked position</h3>
                        <p class="text-xs text-slate-500">Aggregates P&amp;L at the group level</p>
                    </div>
                </div>
                <button type="button" wire:click="toggle" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Close">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                </button>
            </header>

            <form wire:submit="add" autocomplete="off">
                <div class="space-y-5 px-6 py-5">
                    <p class="rounded-xl bg-slate-50 px-4 py-3 text-xs text-slate-600">
                        This new position will be linked to the same trading decision as the current execution.
                    </p>

                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                                Symbol <span class="text-rose-500">*</span>
                            </label>
                            <input type="text" wire:model.blur="symbol" maxlength="32" placeholder="e.g. NG255PUT, NG280C"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 font-mono text-sm uppercase tracking-wide text-slate-900 placeholder:normal-case placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('symbol') border-rose-400 @enderror">
                            @error('symbol') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">
                                Market <span class="text-rose-500">*</span>
                            </label>
                            <select wire:model="market"
                                class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('market') border-rose-400 @enderror">
                                @foreach ($markets as $m)
                                    <option value="{{ $m->value }}">{{ strtoupper($m->value) }}</option>
                                @endforeach
                            </select>
                            @error('market') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    {{-- Direction toggle --}}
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
                                <label class="flex flex-1 cursor-pointer items-center justify-center rounded-lg px-3 py-1.5 text-xs font-semibold uppercase tracking-wider transition {{ $isActive ? $activeCls : 'text-slate-600 hover:text-slate-900' }}">
                                    <input type="radio" wire:model.live="direction" value="{{ $d->value }}" class="sr-only">
                                    {{ $d->value }}
                                </label>
                            @endforeach
                        </div>
                        @error('direction') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        @foreach ([
                            ['key' => 'planned_quantity', 'label' => 'Planned quantity'],
                            ['key' => 'planned_entry',    'label' => 'Planned entry'],
                            ['key' => 'planned_stop',     'label' => 'Planned stop'],
                            ['key' => 'planned_target',   'label' => 'Planned target'],
                        ] as $f)
                            <div class="space-y-1.5">
                                <label class="text-sm font-medium text-slate-700">{{ $f['label'] }}</label>
                                <input type="number" wire:model.blur="{{ $f['key'] }}" step="any" min="0" inputmode="decimal"
                                    class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error($f['key']) border-rose-400 @enderror">
                                @error($f['key']) <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                    </div>
                </div>

                <footer class="flex flex-col-reverse items-stretch gap-3 border-t border-slate-100 bg-slate-50/50 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <button type="button" wire:click="toggle" class="text-sm font-medium text-slate-500 hover:text-slate-700">
                        Cancel
                    </button>
                    <button type="submit" wire:loading.attr="disabled" wire:target="add"
                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-70">
                        <span wire:loading.remove wire:target="add">Plan linked position</span>
                        <span wire:loading wire:target="add" class="inline-flex items-center gap-2">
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
