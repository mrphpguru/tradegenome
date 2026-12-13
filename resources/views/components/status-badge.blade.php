@props(['status'])

@php
    $value = $status instanceof \App\Domain\Trades\Enums\TradeStatus ? $status->value : (string) $status;
    $tone = match ($value) {
        'open'   => 'bg-primary-50 text-primary-700',
        'closed' => 'bg-emerald-50 text-emerald-700',
        default  => 'bg-slate-100 text-slate-700',
    };
@endphp

<span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $tone }}">{{ ucfirst($value) }}</span>
