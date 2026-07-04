<div class="space-y-4">
    {{-- Provenance --}}
    <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-semibold text-slate-900">{{ $specName }}</h2>
                @if ($provenance)
                    <p class="mt-0.5 text-[11px] text-slate-400">
                        Based on <span class="font-medium text-slate-600">{{ str_replace('_', ' ', $provenance['created_from_playbook_id'] ?? '—') }}</span>
                        · Created from <span class="font-medium text-slate-600">House Playbook v{{ $provenance['playbook_version'] ?? '?' }}</span>
                        · detectors {{ collect($provenance['created_from_detector_versions'] ?? [])->map(fn ($v, $k) => "$k $v")->implode(' · ') }}
                    </p>
                @endif
            </div>
            <span class="rounded-full bg-primary-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-primary-600">Price Structure · fact-based</span>
        </div>
    </div>

    {{-- Entry conditions --}}
    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold text-slate-900">Entry conditions</h3>
            <div class="flex items-center gap-2 text-xs">
                <span class="text-slate-400">Direction</span>
                <select wire:model="direction" class="rounded-md border-slate-300 text-xs">
                    <option value="bullish">Long (bullish)</option>
                    <option value="bearish">Short (bearish)</option>
                </select>
                <span class="text-slate-400">Match</span>
                <select wire:model="logic" class="rounded-md border-slate-300 text-xs">
                    <option value="all">ALL (AND)</option>
                    <option value="any">ANY (OR)</option>
                </select>
            </div>
        </div>

        <div class="mt-3 space-y-2">
            @forelse ($entry as $i => $c)
                @php $meta = $schemaByType[$c['type']] ?? null; @endphp
                <div wire:key="cond-{{ $i }}" class="flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 p-2">
                    <input type="checkbox" wire:model="entry.{{ $i }}.enabled" class="rounded border-slate-300 text-primary-600" title="Enable / disable" />
                    <select wire:model="entry.{{ $i }}.type" class="rounded-md border-slate-300 text-xs">
                        @foreach ($schema as $opt)<option value="{{ $opt['type'] }}">{{ $opt['label'] }}</option>@endforeach
                    </select>
                    @if (! $meta || $meta['direction'])
                        <select wire:model="entry.{{ $i }}.dir" class="rounded-md border-slate-300 text-xs">
                            <option value="bullish">bullish</option>
                            <option value="bearish">bearish</option>
                        </select>
                    @endif
                    @if (! $meta || $meta['lookback'])
                        <label class="flex items-center gap-1 text-[11px] text-slate-500">within
                            <input type="number" min="1" max="200" wire:model="entry.{{ $i }}.lookback" class="w-16 rounded-md border-slate-300 text-xs" /> bars
                        </label>
                    @endif
                    <button wire:click="removeCondition({{ $i }})" class="ml-auto rounded p-1 text-slate-400 hover:bg-rose-50 hover:text-rose-600" title="Remove">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22z"/></svg>
                    </button>
                </div>
            @empty
                <p class="rounded-lg border border-dashed border-slate-200 p-3 text-center text-xs text-slate-400">No conditions — this strategy won't trade. Add one below.</p>
            @endforelse
        </div>

        <button wire:click="addCondition" class="mt-2 rounded-md border border-slate-200 px-2.5 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50">+ Add condition</button>
    </div>

    {{-- Risk model --}}
    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 class="text-sm font-semibold text-slate-900">Risk model</h3>
        <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <label class="block"><span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Stop</span>
                <div class="mt-1 flex items-center gap-1"><input type="number" step="0.05" wire:model="stopPct" class="w-full rounded-md border-slate-300 text-sm" /><span class="text-xs text-slate-400">%</span></div>
            </label>
            <label class="block"><span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Target</span>
                <div class="mt-1 flex items-center gap-1"><input type="number" step="0.1" wire:model="targetR" class="w-full rounded-md border-slate-300 text-sm" /><span class="text-xs text-slate-400">R</span></div>
            </label>
            <label class="block"><span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Cooldown</span>
                <div class="mt-1 flex items-center gap-1"><input type="number" min="0" wire:model="cooldown" class="w-full rounded-md border-slate-300 text-sm" /><span class="text-xs text-slate-400">bars</span></div>
            </label>
            <div class="block"><span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Concurrent</span>
                <p class="mt-1 rounded-md bg-slate-50 px-2 py-1.5 text-sm text-slate-400">1 <span class="text-[10px]">(MVP)</span></p>
            </div>
        </div>
        <p class="mt-2 text-[11px] text-slate-400">Position sizing &amp; session filters are next — the model is designed to expand.</p>
    </div>

    @error('stopPct') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror

    <div class="flex items-center gap-3">
        <button wire:click="save" class="rounded-md bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Save changes</button>
        @if ($saved)<span class="text-xs text-emerald-600">Saved {{ $saved }} — open Backtest and Run to see updated results.</span>@endif
    </div>
</div>
