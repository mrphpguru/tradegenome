<div class="space-y-6">
    <div>
        <nav class="flex items-center gap-2 text-xs text-slate-500">
            <a href="{{ route('trades.index') }}" wire:navigate class="hover:text-slate-700">Trades</a>
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
            <span class="font-medium text-slate-700">New trade</span>
        </nav>
        <div class="mt-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Record a trade</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">Legacy trade form. Capture symbol, side, entry, and risk levels.</p>
        </div>
    </div>

    <form wire:submit="save" autocomplete="off" class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            {{-- Position --}}
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center gap-2 border-b border-slate-100 px-6 py-4">
                    <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M9 2a1 1 0 011-1h.01a1 1 0 011 1v1.07a7.002 7.002 0 015.93 5.93H17a1 1 0 110 2h-1.07a7.002 7.002 0 01-5.93 5.93V17a1 1 0 11-2 0v-1.07A7.002 7.002 0 013.07 10H2a1 1 0 110-2h1.07A7.002 7.002 0 019 3.07V2z"/></svg>
                    </span>
                    <div>
                        <h2 class="text-base font-semibold text-slate-900">Position</h2>
                        <p class="text-xs text-slate-500">Symbol, side and entry</p>
                    </div>
                </header>

                <div class="space-y-5 px-6 py-5">
                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Symbol <span class="text-rose-500">*</span></label>
                            <input type="text" wire:model.blur="symbol" maxlength="32" autofocus placeholder="RELIANCE, BTCUSDT…"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 font-mono text-sm uppercase tracking-wide text-slate-900 placeholder:normal-case placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('symbol') border-rose-400 @enderror">
                            @error('symbol') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Market <span class="text-rose-500">*</span></label>
                            <select wire:model="market"
                                class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('market') border-rose-400 @enderror">
                                <option value="">Select market</option>
                                @foreach ($markets as $m)
                                    <option value="{{ $m->value }}">{{ strtoupper($m->value) }}</option>
                                @endforeach
                            </select>
                            @error('market') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Side <span class="text-rose-500">*</span></label>
                            <div class="inline-flex w-full max-w-xs rounded-xl border border-slate-200 bg-slate-50 p-1">
                                @foreach ($sides as $s)
                                    @php
                                        $isActive = $side === $s->value;
                                        $activeCls = $s->value === 'buy'
                                            ? 'bg-emerald-600 text-white shadow-sm shadow-emerald-600/30'
                                            : 'bg-rose-600 text-white shadow-sm shadow-rose-600/30';
                                    @endphp
                                    <label class="flex flex-1 cursor-pointer items-center justify-center rounded-lg px-3 py-1.5 text-xs font-semibold uppercase tracking-wider transition {{ $isActive ? $activeCls : 'text-slate-600 hover:text-slate-900' }}">
                                        <input type="radio" wire:model.live="side" value="{{ $s->value }}" class="sr-only">
                                        {{ $s->value }}
                                    </label>
                                @endforeach
                            </div>
                            @error('side') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Quantity <span class="text-rose-500">*</span></label>
                            <input type="number" wire:model.blur="quantity" step="any" min="0" inputmode="decimal" placeholder="0.00"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('quantity') border-rose-400 @enderror">
                            @error('quantity') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <label class="flex items-center gap-1 text-sm font-medium text-slate-700">Entry price <span class="text-rose-500">*</span></label>
                        <input type="number" wire:model.blur="entry_price" step="any" min="0" inputmode="decimal" placeholder="0.00"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('entry_price') border-rose-400 @enderror">
                        @error('entry_price') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                </div>
            </section>

            {{-- Risk --}}
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                    <div class="flex items-center gap-2">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-amber-50 text-amber-600 ring-1 ring-amber-100">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd"/></svg>
                        </span>
                        <div>
                            <h2 class="text-base font-semibold text-slate-900">Risk management</h2>
                            <p class="text-xs text-slate-500">Stop, target & quick note</p>
                        </div>
                    </div>
                    <span class="text-[11px] font-medium uppercase tracking-wider text-slate-400">Optional</span>
                </header>

                <div class="space-y-5 px-6 py-5">
                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                                <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>
                                Stop loss
                            </label>
                            <input type="number" wire:model.blur="stop_loss" step="any" min="0" inputmode="decimal" placeholder="0.00"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('stop_loss') border-rose-400 @enderror">
                            @error('stop_loss') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="space-y-1.5">
                            <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                Take profit
                            </label>
                            <input type="number" wire:model.blur="take_profit" step="any" min="0" inputmode="decimal" placeholder="0.00"
                                class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-right font-mono text-sm tabular-nums text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('take_profit') border-rose-400 @enderror">
                            @error('take_profit') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div class="space-y-1.5">
                        <label class="text-sm font-medium text-slate-700">Quick note</label>
                        <textarea wire:model.blur="notes" rows="2" maxlength="2000" placeholder="Setup, conviction, market context…"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('notes') border-rose-400 @enderror"></textarea>
                        @error('notes') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                </div>

                <footer class="flex items-center justify-between gap-3 border-t border-slate-100 bg-slate-50/50 px-6 py-4">
                    <a href="{{ route('trades.index') }}" wire:navigate class="text-sm font-medium text-slate-600 hover:text-slate-900">Cancel</a>
                    <button type="submit" wire:loading.attr="disabled" wire:target="save"
                        class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-70">
                        <span wire:loading.remove wire:target="save">Save trade</span>
                        <span wire:loading wire:target="save" class="inline-flex items-center gap-2">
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
        <aside>
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/></svg>
                    </span>
                    <h3 class="text-sm font-semibold text-slate-900">Tips</h3>
                </div>
                <ul class="mt-3 space-y-3 text-sm leading-relaxed text-slate-600">
                    <li class="flex gap-2.5"><span class="mt-1.5 inline-block h-1.5 w-1.5 shrink-0 rounded-full bg-primary-500"></span><span><strong class="text-slate-900">Symbol</strong> is uppercased automatically. For crypto use the full pair (e.g. <span class="font-mono text-xs">BTCUSDT</span>).</span></li>
                    <li class="flex gap-2.5"><span class="mt-1.5 inline-block h-1.5 w-1.5 shrink-0 rounded-full bg-primary-500"></span><span><strong class="text-slate-900">Quantity</strong> supports up to 8 decimal places for fractional positions.</span></li>
                    <li class="flex gap-2.5"><span class="mt-1.5 inline-block h-1.5 w-1.5 shrink-0 rounded-full bg-primary-500"></span><span><strong class="text-slate-900">Stop / Target</strong> &mdash; record your plan before the market moves it for you.</span></li>
                </ul>
            </div>
        </aside>
    </form>
</div>
