{{-- One setting's input (doc 98). $key, $def, $disabled; bound to form.<key>. --}}
@php
    $input = 'rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500 disabled:bg-slate-50 disabled:text-slate-500';
    $id = 'f-'.$key;
    $model = 'wire:model'.(! empty($live) ? '.live.debounce.400ms' : '');
@endphp
@if ($def['type'] === 'number')
    <span class="inline-flex items-center gap-2">
        <input id="{{ $id }}" type="text" inputmode="decimal" {{ $model }}="form.{{ $key }}" @disabled($disabled)
               class="{{ $input }} w-24 text-right font-mono tabular-nums" aria-describedby="{{ $id }}-u">
        <span id="{{ $id }}-u" class="text-sm text-slate-500">{{ $def['unit'] ?? '' }}</span>
    </span>
@elseif ($def['type'] === 'set')
    <span class="flex flex-wrap gap-3">
        @foreach ($def['options'] as $value => $text)
            <label class="inline-flex min-h-[2.25rem] items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" value="{{ $value }}" {{ $model }}="form.{{ $key }}" @disabled($disabled)
                       class="rounded border-slate-300 text-primary-600 focus:ring-primary-500"> {{ $text }}
            </label>
        @endforeach
    </span>
@else
    <select id="{{ $id }}" {{ $model }}="form.{{ $key }}" @disabled($disabled) class="{{ $input }} w-full max-w-full truncate pr-8 sm:w-auto">
        @foreach ($def['options'] as $value => $text)
            <option value="{{ $value }}">{{ $text }}</option>
        @endforeach
    </select>
@endif
