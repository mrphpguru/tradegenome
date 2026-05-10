@props(['direction'])

@php
    $value = $direction instanceof \App\Domain\Execution\Enums\Direction
        ? $direction->value
        : (string) $direction;
    $classes = $value === 'long'
        ? 'px-3 py-1 bg-green-100 text-green-700 rounded font-semibold text-xs'
        : 'px-3 py-1 bg-red-100 text-red-700 rounded font-semibold text-xs';
@endphp

<span class="{{ $classes }}">{{ strtoupper($value) }}</span>
