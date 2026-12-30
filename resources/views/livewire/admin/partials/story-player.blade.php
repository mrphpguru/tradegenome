{{-- The Story played by hand (mockup 131, owner 27 Dec 2026): lab-story.js draws the candles, story-player.js moves the
     clock and draws an option trade's legs and money under them. The page dispatches 'builder-preview' as before. --}}
<div wire:ignore data-builder-chart data-story-player data-charges="{{ $charges ?? '' }}" class="tg-play">
    <div class="tg-play-grid">
        <section class="tg-play-card" aria-label="Candles, legs and money">
            <div class="tg-play-bar">
                <span class="tg-bseg" id="lab-tfs" role="group" aria-label="Candle size">
                    @foreach (['1M', '3M', '5M', '15M', '30M', '1H', '1D'] as $tf)<button type="button" data-tf="{{ $tf }}">{{ $tf }}</button>@endforeach
                </span>
                <button type="button" id="pb-all" class="tg-bpick" aria-pressed="false" aria-label="Show the whole trade">All</button>
            </div>
            <div id="chartwrap" class="tg-bchart">
                <div id="chart"></div><canvas id="storyfg" aria-hidden="true"></canvas>
                <div id="lab-tip" class="tg-btip" role="tooltip" hidden></div>
                <div id="lab-cover" class="tg-bcover">{{ $cover }}</div>
            </div>
            <div id="play-rows"></div>
        </section>
        {{-- a narrow page: a sheet under the chart, pulled up by its handle (as Sentinel's phone chart); a wide one: the side panel --}}
        <div class="tg-play-sheet" id="play-sheet" data-state="peek">
            <button type="button" class="tg-play-pull" id="ps-pull" aria-expanded="false" aria-controls="ps-body"><i></i><span id="ps-text">{{ $cover }}</span><em aria-hidden="true">▲</em></button>
            <div class="tg-play-body" id="ps-body">
        <section id="play-now" class="tg-play-now" aria-live="polite"><p>{{ $cover }}</p></section>
        <div class="tg-play-side">
            <p id="play-key" class="tg-play-key"></p>
            <section class="legs"><h2>The steps of this trade</h2><ol id="play-steps"></ol></section>
            <details id="play-days" class="tg-play-days" hidden></details>
            <section id="play-sumw" hidden><h2>How the money added up</h2><table id="play-sum"></table></section>
            <details id="play-more"><summary><span class="of-legs">Every stored price and what the rule saw</span><span class="of-plain">What the rule saw</span></summary>
                <aside class="panel storypanel tg-bsteps" id="storypanel" hidden aria-label="The trade in detail"></aside>
            </details>
            <button type="button" class="tg-bpick tg-play-theme" onclick="window.tgTheme.toggle()">◐ Dark or light</button>
        </div>
            </div>
        </div>
    </div>
    <div class="tg-play-dock" role="group" aria-label="Play the trade">
        <div id="play-track" class="tg-play-track" role="slider" tabindex="0" aria-label="Time in the trade" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><i></i><u></u></div>
        <div class="tg-play-keys">
            <button type="button" id="pb-step" aria-label="Step before">◀◀<span>step</span></button>
            <button type="button" id="pb-back" aria-label="One candle back">◀<span>candle</span></button>
            <button type="button" id="pb-play" class="main">▶ Play</button>
            <button type="button" id="pb-next" aria-label="One candle on">▶<span>candle</span></button>
            <button type="button" id="pb-speed" aria-label="Play speed"><b>1×</b><span>speed</span></button>
        </div>
    </div>
</div>
