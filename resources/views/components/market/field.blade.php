{{--
    One label/value row. The placeholder rule lives HERE and nowhere else: a null, empty or
    missing value renders the spec's "--" (or "Collecting...") in muted type, so no caller can
    accidentally fabricate a value or invent its own empty state.

    @param string      $label
    @param mixed       $value      null/'' => placeholder
    @param string|null $hint       small note under the value
    @param string      $placeholder  '--' (default) or 'Collecting...'
    @param bool        $wide       stack label above value (long text values)
--}}
@props([
    'label',
    'value' => null,
    'hint' => null,
    'placeholder' => '--',
    'wide' => false,
])

@php
    $isEmpty = $value === null || $value === '' || $value === [];
@endphp

<div @class([
    'gap-1 py-1.5',
    'flex items-baseline justify-between' => ! $wide,
    'flex flex-col' => $wide,
])>
    <dt class="flex-none text-[11px] uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $label }}</dt>
    <dd @class([
        'text-right text-[13px] tabular-nums' => ! $wide,
        'text-[13px]' => $wide,
        'font-medium text-gray-900 dark:text-gray-100' => ! $isEmpty,
        'text-gray-400 dark:text-gray-600' => $isEmpty,
    ])>
        {{ $isEmpty ? $placeholder : $value }}
        @if ($hint)
            <span class="mt-0.5 block text-[11px] font-normal text-gray-400 dark:text-gray-500">{{ $hint }}</span>
        @endif
    </dd>
</div>
