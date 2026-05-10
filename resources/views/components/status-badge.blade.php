@props(['status'])

@php
    $value = $status instanceof \App\Domain\Trades\Enums\TradeStatus ? $status->value : (string) $status;
    $classes = match ($value) {
        'open'      => 'px-3 py-1 bg-blue-100 text-blue-700 rounded font-semibold text-xs',
        'closed'    => 'px-3 py-1 bg-green-100 text-green-700 rounded font-semibold text-xs',
        'cancelled' => 'px-3 py-1 bg-gray-100 text-gray-700 rounded font-semibold text-xs',
        default     => 'px-3 py-1 bg-gray-100 text-gray-700 rounded font-semibold text-xs',
    };
@endphp

<span class="{{ $classes }}">{{ strtoupper($value) }}</span>
