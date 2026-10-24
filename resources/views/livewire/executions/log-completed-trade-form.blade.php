@php
    $input = 'block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30';
    $mono = $input.' font-mono tabular-nums';
    $label = 'text-sm font-medium text-slate-700';
@endphp
<div class="space-y-6">
    <div>
        <nav class="flex items-center gap-2 text-xs text-slate-500">
            <a href="{{ route('executions.index') }}" wire:navigate class="hover:text-slate-700">Executions</a>
            <span class="text-slate-300">/</span>
            <span class="font-medium text-slate-700">Log a completed trade</span>
        </nav>
        <div class="mt-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Log a completed trade</h1>
            <p class="mt-1 max-w-2xl text-sm text-slate-500">
                One trade = one entry fill and its exit fills, exactly as your broker filled them. Times are in your
                timezone ({{ $timezone }}). Fees are the broker's actual fees for each fill. The time your stop was set
                is not recorded.
            </p>
        </div>
    </div>

    @if ($strategies->isEmpty())
        <div class="rounded-2xl border border-slate-200 bg-white p-6 text-sm text-slate-600 shadow-sm">
            You need a strategy first. <a href="{{ route('strategies.create') }}" wire:navigate class="font-semibold text-primary-600">Create a strategy</a>.
        </div>
    @else
        <form wire:submit="save" autocomplete="off" class="space-y-6">
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="border-b border-slate-100 px-6 py-4">
                    <h2 class="text-base font-semibold text-slate-900">Trade</h2>
                    <p class="text-xs text-slate-500">Strategy, instrument, side and your planned levels</p>
                </header>
                <div class="grid grid-cols-1 gap-5 px-6 py-5 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="space-y-1.5 sm:col-span-2">
                        <label class="{{ $label }}">Strategy version <span class="text-rose-500">*</span></label>
                        <select wire:model="strategy_version_id" class="{{ $input }} @error('strategy_version_id') border-rose-400 @enderror">
                            <option value="">Choose…</option>
                            @foreach ($strategies as $s)
                                @foreach ($s->versions as $ver)
                                    <option value="{{ $ver->id }}">{{ $s->name }} · v{{ $ver->version_number }}</option>
                                @endforeach
                            @endforeach
                        </select>
                        @error('strategy_version_id') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Symbol <span class="text-rose-500">*</span></label>
                        <input wire:model="symbol" placeholder="XAUUSDT" class="{{ $mono }} uppercase @error('symbol') border-rose-400 @enderror">
                        @error('symbol') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Market</label>
                        <select wire:model="market" class="{{ $input }}">
                            @foreach ($markets as $m) <option value="{{ $m->value }}">{{ strtoupper($m->value) }}</option> @endforeach
                        </select>
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Side</label>
                        <select wire:model="direction" class="{{ $input }}">
                            <option value="long">Long (buy first)</option>
                            <option value="short">Short (sell first)</option>
                        </select>
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">P&amp;L currency</label>
                        <select wire:model="currency" class="{{ $input }}">
                            @foreach (\App\Livewire\Executions\LogCompletedTradeForm::CURRENCIES as $c) <option value="{{ $c }}">{{ $c }}</option> @endforeach
                        </select>
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Account</label>
                        <select wire:model="execution_environment" class="{{ $input }}">
                            <option value="live">Live (real money)</option>
                            <option value="paper">Paper</option>
                        </select>
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Stop at entry <span class="text-[11px] font-normal text-slate-400">— for R; leave empty if none</span></label>
                        <input wire:model="planned_stop" inputmode="decimal" class="{{ $mono }} @error('planned_stop') border-rose-400 @enderror">
                        @error('planned_stop') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Target <span class="text-[11px] font-normal text-slate-400">— optional</span></label>
                        <input wire:model="planned_target" inputmode="decimal" class="{{ $mono }}">
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="border-b border-slate-100 px-6 py-4">
                    <h2 class="text-base font-semibold text-slate-900">Entry fill</h2>
                </header>
                <div class="grid grid-cols-1 gap-5 px-6 py-5 sm:grid-cols-2 lg:grid-cols-5">
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Time <span class="text-rose-500">*</span></label>
                        <input type="datetime-local" wire:model="entry_at" class="{{ $mono }} @error('entry_at') border-rose-400 @enderror">
                        @error('entry_at') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Quantity <span class="text-rose-500">*</span></label>
                        <input wire:model="entry_quantity" inputmode="decimal" class="{{ $mono }} @error('entry_quantity') border-rose-400 @enderror">
                        @error('entry_quantity') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Price <span class="text-rose-500">*</span></label>
                        <input wire:model="entry_price" inputmode="decimal" class="{{ $mono }} @error('entry_price') border-rose-400 @enderror">
                        @error('entry_price') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Fee (actual) <span class="text-rose-500">*</span></label>
                        <input wire:model="entry_fees" inputmode="decimal" class="{{ $mono }} @error('entry_fees') border-rose-400 @enderror">
                        @error('entry_fees') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-1.5">
                        <label class="{{ $label }}">Broker order id</label>
                        <input wire:model="entry_order_id" class="{{ $mono }}">
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                    <div>
                        <h2 class="text-base font-semibold text-slate-900">Exit fills</h2>
                        <p class="text-xs text-slate-500">In time order. When the exits add up to the entry quantity the trade closes; otherwise it stays open.</p>
                    </div>
                    <button type="button" wire:click="addExit" class="rounded-xl border border-slate-200 px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">+ Add exit</button>
                </header>
                <div class="space-y-4 px-6 py-5">
                    @error('exits') <p class="rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">{{ $message }}</p> @enderror
                    @foreach ($exits as $i => $x)
                        <div wire:key="exit-{{ $i }}" class="grid grid-cols-1 items-end gap-4 sm:grid-cols-2 lg:grid-cols-6">
                            <div class="space-y-1.5">
                                <label class="{{ $label }}">Exit {{ $i + 1 }} time</label>
                                <input type="datetime-local" wire:model="exits.{{ $i }}.at" class="{{ $mono }} @error('exits.'.$i.'.at') border-rose-400 @enderror">
                                @error('exits.'.$i.'.at') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                            </div>
                            <div class="space-y-1.5">
                                <label class="{{ $label }}">Quantity</label>
                                <input wire:model="exits.{{ $i }}.quantity" inputmode="decimal" class="{{ $mono }} @error('exits.'.$i.'.quantity') border-rose-400 @enderror">
                            </div>
                            <div class="space-y-1.5">
                                <label class="{{ $label }}">Price</label>
                                <input wire:model="exits.{{ $i }}.price" inputmode="decimal" class="{{ $mono }} @error('exits.'.$i.'.price') border-rose-400 @enderror">
                            </div>
                            <div class="space-y-1.5">
                                <label class="{{ $label }}">Fee (actual)</label>
                                <input wire:model="exits.{{ $i }}.fees" inputmode="decimal" class="{{ $mono }} @error('exits.'.$i.'.fees') border-rose-400 @enderror">
                                @error('exits.'.$i.'.fees') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                            </div>
                            <div class="space-y-1.5">
                                <label class="{{ $label }}">How it closed</label>
                                <select wire:model="exits.{{ $i }}.kind" class="{{ $input }}">
                                    <option value="exit">Exit (manual)</option>
                                    <option value="target">Target order</option>
                                    <option value="stop">Stop order</option>
                                </select>
                            </div>
                            <div class="flex gap-2">
                                <input wire:model="exits.{{ $i }}.order_id" placeholder="order id" class="{{ $mono }}">
                                <button type="button" wire:click="removeExit({{ $i }})" class="rounded-xl border border-slate-200 px-3 text-sm text-slate-500 hover:text-rose-600" title="Remove this exit">✕</button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white px-6 py-5 shadow-sm">
                <label class="{{ $label }}">Note <span class="text-[11px] font-normal text-slate-400">— optional; the full review goes in the journal after saving</span></label>
                <input wire:model="notes" class="{{ $input }} mt-1.5">
                <div class="mt-5 flex justify-end">
                    <button type="submit" class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-primary-700">Save trade</button>
                </div>
            </section>
        </form>
    @endif
</div>
