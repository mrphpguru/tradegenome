@props(['value' => null, 'placeholder' => '—', 'muted' => false])

@php
    if ($value === null || $value === '') {
        $rendered = $placeholder;
    } elseif (is_string($value) && str_contains($value, '.')) {
        $rendered = rtrim(rtrim($value, '0'), '.');
        if ($rendered === '' || $rendered === '-') {
            $rendered = '0';
        }
    } else {
        $rendered = (string) $value;
    }
@endphp

<span {{ $attributes->class(['tg-num', 'text-muted' => $muted]) }}>{{ $rendered }}</span>
