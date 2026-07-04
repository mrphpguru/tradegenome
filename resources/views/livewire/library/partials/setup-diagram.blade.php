{{-- Setup-diagram wrapper — dispatches to the renderer for the illustration type (price / oscillator /
     payoff). Expects $diagram, $diagramType, $strategy, $levelColor. --}}
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h2 class="text-sm font-semibold text-slate-900">The setup at a glance</h2>
    @switch($diagramType ?? 'price')
        @case('oscillator')
            @include('livewire.library.partials.rsi-diagram')
            @break
        @case('payoff')
            @include('livewire.library.partials.payoff-diagram')
            @break
        @default
            @include('livewire.library.partials.price-diagram')
    @endswitch
    <p class="mt-1 text-[11px] text-slate-400">Illustrative — an idealized example to show the shape of the setup, not a real trade.</p>
</section>
