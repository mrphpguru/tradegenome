@props(['id', 'title', 'kind' => 'drawer', 'static' => false])
{{-- DS-1 overlay for the public lab: a side drawer on wide space, a bottom sheet on narrow space, or a centred pop-up. Esc closes (native dialog). --}}
<dialog id="{{ $id }}" class="lab-ov {{ $kind }}" aria-labelledby="{{ $id }}-t" @if ($static) wire:ignore @else wire:ignore.self @endif>
    <div class="dh"><b id="{{ $id }}-t">{{ $title }}</b><button type="button" class="lab-btn q" data-close aria-label="Close">✕</button></div>
    <div class="db">{{ $slot }}</div>
</dialog>
