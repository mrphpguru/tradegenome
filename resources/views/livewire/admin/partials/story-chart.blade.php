{{-- The Story host (resources/js/lab-story.js): candles, the story drawn on them, its steps. The builder's chart and a
     tested trade's story page both use it; the page dispatches 'builder-preview' with {examples: [{story, bars}]}. --}}
<div wire:ignore data-builder-chart class="space-y-2">
    <div class="flex flex-wrap items-center gap-2">
        <span class="tg-bseg" id="lab-tfs" role="group" aria-label="Timeframe">
            @foreach (['1M', '3M', '5M', '15M', '30M', '1H', '4H', '1D'] as $tf)<button type="button" data-tf="{{ $tf }}">{{ $tf }}</button>@endforeach
        </span>
        <span class="tg-bseg"><button type="button" id="play" class="pri">▶ Play</button><button type="button" id="speed" value="4" aria-label="Play speed">1×</button></span>
    </div>
    <div id="chartwrap" class="tg-bchart">
        <div id="chart"></div><canvas id="storyfg" aria-hidden="true"></canvas>
        <div id="lab-tip" class="tg-btip" role="tooltip" hidden></div>
        <div id="lab-cover" class="tg-bcover">{{ $cover }}</div>
    </div>
    <aside class="panel storypanel tg-bsteps" id="storypanel" hidden aria-label="The example's steps"></aside>
</div>
