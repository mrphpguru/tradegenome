@props(['tag', 'until' => null])
{{-- The delay tag every public item carries (doc 111 §6); Indian markets link the SEBI circular. --}}
@php($before = \Illuminate\Support\Str::before($tag->label, '('))
<span {{ $attributes->merge(['class' => 'lab-chip lab-tag']) }}>@if ($tag->ruleLink){{ $before }}(<a href="{{ $tag->ruleLink }}" rel="noopener" target="_blank">SEBI education rule</a>){{ \Illuminate\Support\Str::after($tag->label, ')') }}@else{{ $tag->label }}@endif @if ($until && ! str_contains($tag->label, 'data to'))· data to {{ $until->timezone('Asia/Kolkata')->format('j M') }}@endif</span>
