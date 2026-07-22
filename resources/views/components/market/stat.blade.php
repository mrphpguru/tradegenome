{{--
    A headline figure — used in the header strip and the summary sidebar where a value needs to
    read at a glance rather than sit in a label/value list. Same placeholder rule as x-market.field.

    @param string      $label
    @param mixed       $value
    @param string|null $sub
    @param string      $placeholder
--}}
@props([
    'label',
    'value' => null,
    'sub' => null,
    'placeholder' => '--',
])

@php
    $isEmpty = $value === null || $value === '';
@endphp

<div {{ $attributes->merge(['class' => 'min-w-0']) }}>
    <div class="text-[10px] uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $label }}</div>
    <div @class([
        'mt-0.5 truncate text-[15px] font-semibold tabular-nums leading-tight',
        'text-gray-900 dark:text-gray-100' => ! $isEmpty,
        'text-gray-400 dark:text-gray-600' => $isEmpty,
    ])>{{ $isEmpty ? $placeholder : $value }}</div>
    @if ($sub)
        <div class="mt-0.5 truncate text-[11px] text-gray-400 dark:text-gray-500">{{ $sub }}</div>
    @endif
</div>
