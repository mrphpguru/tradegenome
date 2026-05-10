@props(['side'])

@php
    $value = match (true) {
        $side instanceof \App\Domain\Trades\Enums\TradeSide,
        $side instanceof \App\Domain\Execution\Enums\LegSide => $side->value,
        default => (string) $side,
    };
    $classes = $value === 'buy'
        ? 'px-3 py-1 bg-green-100 text-green-700 rounded font-semibold text-xs'
        : 'px-3 py-1 bg-red-100 text-red-700 rounded font-semibold text-xs';
    $label = strtoupper($value);
@endphp

<span class="{{ $classes }}">{{ $label }}</span>
