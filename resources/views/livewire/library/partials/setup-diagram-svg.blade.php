{{-- The raw setup-diagram SVG (no section wrapper) — dispatches to the renderer for the
     illustration type. Expects $diagram, $diagramType, $strategy, $levelColor. Reused by the
     combined "Learn this strategy" viewer as both a tile and a full slide. --}}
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
