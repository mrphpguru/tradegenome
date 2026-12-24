{{-- Price action start (owner 24 Dec 2026): trend lines, levels, market structure and candle shapes from the Mark Library, one card each. Every setting is the
     trader's choice; the blocks and words come from contracts/strategy_vocabulary.json, the starting values from the library.
     Same cards for every market. --}}
@php $kind = $ir['setup'][0]['block'] ?? 'trend_line'; @endphp
<div class="tg-st-chips" role="group" aria-label="Price action">
    @foreach (['trend_line' => 'Trend line', 'level' => 'Level', 'structure' => 'Structure', 'candle_shape' => 'Candle'] as $b => $l)<button type="button" class="tg-st-pill" aria-pressed="{{ $kind === $b ? 'true' : 'false' }}" @if ($kind !== $b) wire:click="startKind('{{ $b }}')" @endif>{{ $l }}</button>@endforeach
    @foreach (['Zone'] as $soon)<button type="button" class="tg-st-pill" disabled aria-label="{{ $soon }}, coming soon">{{ $soon }}</button>@endforeach
    <span>coming soon</span>
</div>
@include('livewire.admin.partials.builder-price-'.(['level' => 'level', 'structure' => 'structure', 'candle_shape' => 'candle'][$kind] ?? 'line'))
