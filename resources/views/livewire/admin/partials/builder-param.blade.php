{{-- One setting of a rule block as a dropdown or a number (strategy builder). Needs: $p (name), $s (spec), $path (wire path), $opts (ref options), $timeframes, $input. --}}
@php
    $id = 'f-'.str_replace(['.', '_'], '-', $path);
    $label = ['tf' => 'chart', 'tfs' => 'charts', 'at' => 'at', 'atr_mult' => 'ATR ×', 'at_r' => 'at R', 'r' => 'R', 'offset_pts' => 'beyond, pts', 'valid_bars' => 'valid for, candles', 'min_pct' => 'at least, %', 'swing_bars' => 'swing size, candles', 'min_atr' => 'at least, ATR', 'atr_period' => 'ATR period', 'patterns' => 'candle shape (any one)', 'min_away_atr' => 'ran first, ATR', 'cross_bars' => 'no zigzag: look back, candles', 'max_crosses' => 'at most, crosses', 'items' => 'levels to mark (each drawn with its name)'][$p] ?? str_replace('_', ' ', $p);
    $field = 'min-h-9 rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500';
@endphp
<div class="flex min-w-0 max-w-full flex-col gap-1">
    <label for="{{ $id }}" class="text-xs text-slate-500">{{ $label }}@if (isset($s['unit']) && ! in_array($s['type'], ['enum', 'ref', 'level', 'timeframe'], true) && ! str_contains($label, ',')) <span class="text-slate-400">({{ $s['unit'] }})</span>@endif</label>
    @switch($s['type'])
        @case('timeframe')
            <select id="{{ $id }}" wire:model.live="{{ $path }}" class="{{ $field }} pr-8">
                @unless ($s['required'] ?? false)<option value="">—</option>@endunless
                @foreach ($timeframes as $tf)<option value="{{ $tf }}">{{ strtoupper($tf) }}</option>@endforeach
            </select>
            @break
        @case('timeframes')
            <div id="{{ $id }}" class="flex flex-wrap gap-1.5" role="group" aria-label="{{ $label }}">
                @foreach ($timeframes as $tf)
                    <label class="inline-flex min-h-9 items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-2.5 text-sm text-slate-700">
                        <input type="checkbox" value="{{ $tf }}" wire:model.live="{{ $path }}" class="tg-check">{{ strtoupper($tf) }}
                    </label>
                @endforeach
            </div>
            @break
        @case('enums')
            <div id="{{ $id }}" class="flex flex-wrap gap-1.5" role="group" aria-label="{{ $label }}">
                @php $picked = (array) data_get(['ir' => $ir], $path, []); @endphp
                @foreach ($s['values'] as $v)
                    <label class="inline-flex min-h-9 items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-2.5 text-sm text-slate-700">
                        <input type="checkbox" value="{{ $v }}" @checked(in_array($v, $picked, true)) wire:click="toggleChoice('{{ $path }}', '{{ $v }}')" class="tg-check">{{ str_replace('_', ' ', $v) }}
                    </label>
                @endforeach
            </div>
            @break
        @case('marks')
            {{-- Mark levels (SB-4, owner 18 Dec 2026): tick sessions and levels from the global lists (doc 75, config/levels.json) --}}
            @php $picked = (array) data_get(['ir' => $ir], $path, []); @endphp
            <div id="{{ $id }}" class="flex w-full flex-col gap-2" role="group" aria-label="levels to mark">
                @foreach (\App\Domain\StrategyCompiler\Blocks\LevelRegistry::markOptions($ir['market'] ?? null) as $group => $items)
                    {{-- the long "earlier levels" list stays folded until one of them is used --}}
                    <details class="group" @if ($loop->first || array_intersect(array_keys($items), $picked) !== []) open @endif>
                        <summary class="cursor-pointer py-1 text-xs text-slate-500">{{ $group }}</summary>
                        <div class="mt-1 flex flex-wrap gap-1.5">
                            @foreach ($items as $v => $l)
                                <label class="inline-flex min-h-9 items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-2.5 text-sm text-slate-700">
                                    <input type="checkbox" value="{{ $v }}" @checked(in_array($v, $picked, true)) wire:click="toggleChoice('{{ $path }}', '{{ $v }}')" class="tg-check">{{ $l }}
                                </label>
                            @endforeach
                        </div>
                    </details>
                @endforeach
                @foreach (array_diff($picked, array_merge(...array_values(array_map('array_keys', \App\Domain\StrategyCompiler\Blocks\LevelRegistry::markOptions($ir['market'] ?? null))))) as $bad)
                    <label class="inline-flex min-h-9 w-fit items-center gap-1.5 rounded-xl border border-rose-300 bg-rose-50 px-2.5 text-sm text-rose-700">
                        <input type="checkbox" checked wire:click="toggleChoice('{{ $path }}', '{{ $bad }}')" class="tg-check">{{ $bad }} (not in this market's lists)
                    </label>
                @endforeach
                @if ($picked !== [])
                    <p class="text-xs text-slate-500">Marked: {{ implode(' · ', array_map(fn ($x) => str_starts_with($x, 'session:') && \App\Domain\MarketData\Sessions\SessionCatalog::namedWindow(substr($x, 8)) ? \App\Domain\MarketData\Sessions\SessionCatalog::words(['session' => substr($x, 8)], $ir['tz'] ?? 'UTC') : \App\Domain\StrategyCompiler\Blocks\LevelRegistry::markName($x), $picked)) }}</p>
                @endif
            </div>
            @break
        @case('enum')
            <select id="{{ $id }}" wire:model.live="{{ $path }}" class="{{ $field }} pr-8 max-w-full">
                @foreach ($s['values'] as $v)<option value="{{ $v }}">{{ \App\Livewire\Admin\StrategyBuilder::choiceWords($s, $v) }}</option>@endforeach
            </select>
            @break
        @case('ref')
        @case('level')
            <select id="{{ $id }}" wire:model.live="{{ $path }}" class="{{ $field }} pr-8 max-w-full">
                <option value="">Pick a step…</option>
                @if ($s['type'] === 'level')<option value="signal_candle">the signal candle</option>@endif
                @foreach ($opts as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach
            </select>
            @break
        @case('bool')
            <label class="inline-flex min-h-9 items-center gap-2 text-sm text-slate-700">
                <input id="{{ $id }}" type="checkbox" wire:model.live="{{ $path }}" class="tg-check"> yes
            </label>
            @break
        @case('time')
            <input id="{{ $id }}" type="time" wire:model.live.blur="{{ $path }}" class="{{ $field }} w-32">
            @break
        @default
            <input id="{{ $id }}" type="number" inputmode="decimal" step="{{ $s['type'] === 'int' ? 1 : 'any' }}" @isset($s['min']) min="{{ $s['min'] }}" @endisset @isset($s['max']) max="{{ $s['max'] }}" @endisset
                   wire:model.live.blur="{{ $path }}" class="{{ $field }} w-28 font-mono tabular-nums">
    @endswitch
</div>
