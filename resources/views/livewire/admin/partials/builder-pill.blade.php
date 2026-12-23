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
    @case('time')
        <input id="{{ $pid }}" type="time" class="tg-st-pill" wire:model.live.blur="{{ $path }}">
        @break
    @default
        <input id="{{ $pid }}" type="number" class="tg-st-pill" @isset($spec['min']) min="{{ $spec['min'] }}" @endisset @isset($spec['max']) max="{{ $spec['max'] }}" @endisset
            step="{{ $spec['type'] === 'int' ? 1 : 'any' }}" wire:model.live.blur="{{ $path }}">
@endswitch
