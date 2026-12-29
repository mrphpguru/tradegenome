{{-- One setting inside a sentence (mockup 120): a pill select or number. Needs $path, $spec, $only (enum values to offer, or null), $timeframes, $levelOptions; optional $tfWords ("15-minute"). --}}
@php $pid = 'p-'.str_replace(['.', '_'], '-', $path); @endphp
<label class="sr-only" for="{{ $pid }}">{{ $spec['unit'] ?? str_replace('_', ' ', \Illuminate\Support\Str::afterLast($path, '.')) }}</label>
@switch($spec['type'])
    @case('timeframe')
        <select id="{{ $pid }}" class="tg-st-pill" wire:model.live="{{ $path }}">
            @foreach ($timeframes as $tf)<option value="{{ $tf }}">{{ ($tfWords ?? [])[$tf] ?? $tf }}</option>@endforeach
        </select>
        @break
    @case('enum')
        <select id="{{ $pid }}" class="tg-st-pill" wire:model.live="{{ $path }}">
            @foreach ($only ?? $spec['values'] as $v)<option value="{{ $v }}">{{ $spec['labels'][$v] ?? \App\Livewire\Admin\StrategyBuilder::choiceWords($spec, $v) }}</option>@endforeach
        </select>
        @break
    @case('ref')
        <select id="{{ $pid }}" class="tg-st-pill" wire:model.live="{{ $path }}">
            @foreach ($levelOptions as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach
        </select>
        @break
    @case('marks')
        {{-- Mark Library levels in a sentence (29 Dec 2026: the range and room checks showed an empty number box): a pill that opens the tick lists --}}
        @php
            $picked = (array) data_get(['ir' => $ir], $path, []);
            $lists = ($spec['picker'] ?? null) === 'room' ? \App\Domain\StrategyCompiler\Blocks\MarkCatalog::roomOptions($ir['market'] ?? null)
                : \App\Domain\StrategyCompiler\Blocks\MarkCatalog::options($ir['market'] ?? null);
        @endphp
        <details id="{{ $pid }}" class="relative inline-block align-middle">
            <summary class="tg-st-pill cursor-pointer list-none">{{ $picked === [] ? 'pick levels' : implode(', ', array_map(fn ($x) => \App\Domain\StrategyCompiler\Blocks\MarkCatalog::name($x), $picked)) }} ▾</summary>
            <div class="mt-2 flex w-full max-w-xl flex-col gap-2 rounded-xl border border-slate-200 bg-white p-3" role="group" aria-label="levels">
                @foreach ($lists as $group => $items)
                    <p class="text-xs text-slate-500">{{ $group }}</p>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($items as $v => $l)
                            <label class="inline-flex min-h-9 items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-2.5 text-sm text-slate-700">
                                <input type="checkbox" value="{{ $v }}" @checked(in_array($v, $picked, true)) wire:click="toggleChoice('{{ $path }}', '{{ $v }}')" class="tg-check">{{ $l }}
                            </label>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </details>
        @break
    @case('time')
        <input id="{{ $pid }}" type="time" class="tg-st-pill" wire:model.live.blur="{{ $path }}">
        @break
    @default
        <input id="{{ $pid }}" type="number" class="tg-st-pill" @isset($spec['min']) min="{{ $spec['min'] }}" @endisset @isset($spec['max']) max="{{ $spec['max'] }}" @endisset
            step="{{ $spec['type'] === 'int' ? 1 : 'any' }}" wire:model.live.blur="{{ $path }}">
@endswitch
