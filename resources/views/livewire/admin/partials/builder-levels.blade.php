{{-- The Mark Library's levels for this market, to tap: one list for the Level start and for a candle shape at a level. Needs $blocks, $ir. --}}
@php
    $most = $blocks['level']['params']['items']['max_items'];
    $picked = (array) ($ir['setup'][0]['params']['items'] ?? []);
    $full = count($picked) >= $most;
@endphp
<div class="tg-st-line" id="p-ir-setup-0-params-items" tabindex="-1">
    <span><b>Which levels count?</b> Tap the ones you want{{ $full ? ' ('.$most.' at most)' : '' }}. Any one of them can start the trade.</span>
</div>
@foreach (\App\Domain\StrategyCompiler\Blocks\MarkCatalog::levelGroups($ir['market'] ?? null, ($withPoi ?? false) === true) as $g)
    <div class="tg-st-chips tg-st-levels" role="group" aria-label="{{ $g['title'] }}" x-data="{ more: false }">
        <span>{{ $g['title'] }}</span>
        @foreach ($g['main'] + $g['more'] as $item => $label)
            @php $on = in_array($item, $picked, true); @endphp
            <button type="button" class="tg-st-pill" wire:key="lv-{{ $item }}" aria-pressed="{{ $on ? 'true' : 'false' }}" wire:click="toggleChoice('ir.setup.0.params.items', '{{ $item }}')"
                @disabled(! $on && $full) @if (! $on && isset($g['more'][$item])) x-show="more" x-cloak @endif>{{ $on ? '✓ ' : '' }}{{ $label }}</button>
        @endforeach
        @if ($g['more'] !== [])<button type="button" class="tg-st-pill" x-on:click="more = ! more" :aria-expanded="more" x-text="more ? '− Less' : '+ More'">+ More</button>@endif
    </div>
@endforeach
@if ($picked === [])<p class="tg-st-help">Tap at least one level: without one the trade has nothing to start from.</p>@endif
