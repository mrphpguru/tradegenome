{{-- The rule rows of one level (doc 98): Default, a strategy, or one strategy × market × wallet (cell).
     $defsHere, $ruleDefs, $isStrategy (inherits), $isCell, $inheritWord, $cm, $cw, $fold (groups folded, Size open). --}}
@foreach ($groups($defsHere) as $group => $defs)
    @php
        $own = $isStrategy ? collect($defs)->keys()->filter(fn ($k) => empty($useDefault[$k]))->count() : 0;
    @endphp
    @if ($fold)
        <details wire:ignore.self class="group mt-4 rounded-xl border border-slate-200 bg-white px-4 py-1" @if ($group === 'Size') open @endif wire:key="grp-{{ $group }}">
            <summary class="flex min-h-[2.75rem] cursor-pointer list-none items-center justify-between gap-3 text-sm font-semibold text-slate-900">
                <span>{{ $group }}</span>
                <span class="text-xs font-normal text-slate-500">{{ $own ? $own.' own · ' : '' }}{{ count($defs) }} {{ count($defs) === 1 ? 'setting' : 'settings' }} <span class="ml-1 inline-block transition group-open:rotate-180">▾</span></span>
            </summary>
            <div class="pb-3">
    @else
        <h3 class="mt-6 text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">{{ $group }}</h3>
    @endif
    @if ($group === 'Running the trade')
        <p class="mt-2 rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900" role="note">Not used. An automated strategy runs exactly as tested: its own SL, its own exit (EMA5 and FVG: the 1R target; EMA buy 15M and Trendline F1: their own trail). Owner rule, 30 Nov 2026.</p>
    @endif
    @foreach ($defs as $key => $def)
            @php
                $inherit = $isStrategy && ! empty($useDefault[$key]);
                $skip = $isCell && (($key === 'size_qty' && ($form['size_method'] ?? 'risk') === 'risk')
                    || ($key === 'risk_money' && ($form['risk_by'] ?? 'pct') !== 'money')
                    || ($key === 'risk_pct' && ($form['risk_by'] ?? 'pct') === 'money'));
            @endphp
            @continue($skip)
            <div class="mt-3 grid gap-2 border-t border-slate-100 pt-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center" wire:key="rule-{{ $key }}">
                <div class="min-w-0">
                    <label for="f-{{ $key }}" class="text-sm text-slate-900">{{ $def['label'] }}</label>
                    @if (in_array($key, \App\Domain\AutoTrade\Support\RuleCatalog::AS_TESTED_OFF, true))<p class="text-xs font-medium text-amber-700">Not used: automation runs as tested</p>@endif
                    @if (isset($def['ceiling']) && $def['type'] === 'number' && empty($def['hide_ceiling']))<p class="text-xs text-slate-400">safety ceiling {{ $def['ceiling'] }}</p>@endif
                    @if ($isCell && $key === 'size_qty')<p class="text-xs text-slate-400">max here: {{ $acc['max_qty_'.$cm.'_'.$cw] ?? 'none yet' }} (Limits)</p>@endif
                    @if ($isCell && $key === 'risk_money')<p class="text-xs text-slate-400">in {{ $cw === 'INR' ? '₹' : '$' }}; never above your max risk per trade (Limits)</p>@endif
                    @error('form.'.$key) <p class="text-sm text-rose-600" role="alert">{{ $message }}</p> @enderror
                </div>
                <div class="flex min-w-0 flex-wrap items-center gap-3 sm:justify-end">
                    @include('livewire.auto-trade.field', ['key' => $key, 'def' => $def, 'disabled' => $inherit, 'live' => $fold])
                    @if (isset($def['level_key']))
                        @include('livewire.auto-trade.field', ['key' => $def['level_key'], 'def' => $ruleDefs[$def['level_key']], 'disabled' => $inherit, 'live' => $fold])
                    @endif
                    @if ($isStrategy)
                        <label class="inline-flex min-h-[2.25rem] cursor-pointer items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" wire:model.live="useDefault.{{ $key }}" class="tg-check"> {{ $inheritWord }}
                        </label>
                    @endif
                </div>
            </div>
    @endforeach
    @if ($fold)
            </div>
        </details>
    @endif
@endforeach
