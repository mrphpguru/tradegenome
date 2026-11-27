{{-- An on/off switch (DS-1 shared part). Pass the Livewire action: <x-tg.switch :on="$on" label="Automate" wire:click="…" />. --}}
@props(['on' => false, 'label' => '', 'disabled' => false])
<button type="button" role="switch" aria-checked="{{ $on ? 'true' : 'false' }}" aria-label="{{ $label }}" @disabled($disabled)
    {{ $attributes->merge(['class' => 'relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-40 '.($on ? 'bg-primary-600' : 'bg-slate-300')]) }}>
    <span class="inline-block h-5 w-5 transform rounded-full bg-white shadow transition {{ $on ? 'translate-x-6' : 'translate-x-1' }}"></span>
</button>
