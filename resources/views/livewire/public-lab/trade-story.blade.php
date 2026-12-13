@php
    $at = $trade->entryAt->timezone('Asia/Kolkata');
    $back = route('publiclab.strategy', ['market' => $page->marketKey, 'id' => $page->id]);
@endphp
@push('lab-head')
    @if ($theme)<script>document.documentElement.dataset.theme = @json($theme);</script>@endif
    @vite('resources/js/lab-story.js')
@endpush
<div class="lab-trade" data-lab-trade data-replay="{{ $replayUrl }}" data-mode="{{ $challenge ? 'ask' : 'told' }}" data-card='@json($card)' @if ($shot) data-shot="1" @endif @if ($atMs) data-at="{{ $atMs }}" @endif>
    <x-tg.lab-top><span>{{ $page->marketName }}: {{ \Illuminate\Support\Str::before($page->tag->label, ' · education only') }}</span></x-tg.lab-top>

    <div class="lab-trade-head">
        <a class="lab-icon" href="{{ $back }}" aria-label="Back to {{ $page->name }}">←</a>
        <span class="lab-trade-t"><b>{{ $page->name }}</b>
            <span class="m3">{{ $challenge ? 'Would you take it? · a real past trade' : ($paper ? 'Paper' : 'Backtest').' · '.$at->format('j M Y, H:i').' IST · '.($trade->side === 'long' ? '▲ long' : '▼ short') }}</span></span>
        <button type="button" class="lab-icon lab-talk" data-open="talk" aria-label="Comments on this trade ({{ $talk }})">💬@if ($talk)<small>{{ $talk }}</small>@endif</button>
        <span class="lab-pager" aria-label="Trade {{ $n }} of {{ $of }}">
            @if ($prev)<a class="lab-icon" href="{{ $prev }}" aria-label="Previous trade">‹</a>@else<span class="lab-icon off" aria-hidden="true">‹</span>@endif
            <span class="mono">{{ $n }}/{{ $of }}</span>
            @if ($next)<a class="lab-icon" href="{{ $next }}" aria-label="Next trade">›</a>@else<span class="lab-icon off" aria-hidden="true">›</span>@endif
        </span>
    </div>

    <main class="lab-trade-body">
        <section class="lab-trade-chart" wire:ignore>
            {{-- one line (owner 12 Dec 2026): the strategy's own timeframe first and selected, the rest scroll sideways;
                 Play, speed and Details always on screen --}}
            <div class="lab-trade-bar" role="toolbar" aria-label="Chart">
                <span class="lab-seg lab-tfs" id="lab-tfs" role="group" aria-label="Timeframe">
                    @foreach (['1M', '3M', '5M', '15M', '1H'] as $tf)
                        <button type="button" data-tf="{{ $tf }}" aria-pressed="false">{{ $tf }}</button>
                    @endforeach
                </span>
                <span class="lab-trade-act">
                    <span class="lab-seg">
                        <button type="button" id="play" class="pri">▶ Play</button>
                        <button type="button" id="speed" value="4" aria-label="Play speed">1×</button>
                    </span>
                    <button type="button" id="lab-details" class="lab-btn lab-details" disabled title="Opens when the trade has ended in the replay">📋 Details</button>
                    <span id="lab-point" class="lab-point" hidden>The full trade is here</span>
                </span>
            </div>
            <div id="chartwrap" class="lab-chartwrap">
                <div id="chart"></div><canvas id="storyfg" aria-hidden="true"></canvas>
                <div id="lab-tip" class="lab-tip" role="tooltip" hidden></div>
                <div id="lab-cover" class="lab-cover">Opening the story…</div>
                {{-- the end of the story (owner 12 Dec 2026: the card popped up at once and the Details button was off the
                     phone screen): a result strip on the chart itself; the card opens only when tapped --}}
                <div id="lab-end" class="lab-end" role="status" hidden title="Open the trade details">
                    <span id="lab-end-text" class="lab-end-t"></span>
                </div>
            </div>
            <div id="lab-ask" class="lab-ask" hidden>
                <p><b>Paused at the setup.</b> The rule's steps so far are on the chart. Would you take this trade?</p>
                <fieldset class="lab-stopset">
                    <legend class="m2">Your stop, against the rule's stop</legend>
                    <div class="lab-chips" role="radiogroup">
                        @foreach (['0.5' => '½ × tighter', '1' => 'As written', '1.5' => '1.5 × wider', '2' => '2 × wider'] as $v => $label)
                            <label class="lab-chip"><input type="radio" name="own-stop" value="{{ $v }}" @checked($v === '1')> {{ $label }}</label>
                        @endforeach
                    </div>
                </fieldset>
                <div class="lab-row"><button type="button" class="lab-btn pri" data-choice="take">✓ Take it</button><button type="button" class="lab-btn" data-choice="skip">✗ Skip it</button></div>
            </div>
            <p id="lab-said" class="m2" role="status"></p>
            @if ($challenge)
                <div id="lab-again" hidden><div class="lab-row lab-gap">
                    <a class="lab-btn" href="{{ $againUrl }}">🔁 Play this trade again</a>
                    @if ($card['challenge'])<a class="lab-btn pri" href="{{ $card['challenge'] }}">▶ Another trade</a>@endif
                </div></div>
            @endif
        </section>
        <aside class="panel storypanel lab-storypanel" id="storypanel" wire:ignore hidden aria-label="The trade's story"></aside>
    </main>

    {{-- the trade card (owner 12 Dec 2026 "when story end people want to see the complete details of trade"): opens when
         Play reaches the end, or from "Trade details" once the replay has passed the exit; filled by lab-story.js --}}
    <x-tg.lab-overlay id="talk" title="Comments on this trade">
        <livewire:public-lab.comments :market="$page->marketKey" :strategy-id="$page->id" :entry-ms="$trade->entryMs()" :key="'talk-'.$trade->entryMs()" />
    </x-tg.lab-overlay>

    <x-tg.lab-overlay id="tradecard" title="Trade details" kind="drawer" :static="true"><div id="lab-card" aria-live="polite"></div></x-tg.lab-overlay>

    <footer class="lab-foot"><x-tg.lab-tag :tag="$page->tag" :until="$page->shownUntil" /> {{ $page->tag->disclaimer }} The story is the strategy's own record of the trade, as its rule saw it. Charts: <a href="https://www.tradingview.com/" rel="noopener" target="_blank">TradingView Lightweight Charts</a>. <x-tg.lab-links /></footer>
</div>
