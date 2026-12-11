@php
    $at = $trade->entryAt->timezone('Asia/Kolkata');
    $back = route('publiclab.strategy', ['market' => $page->marketKey, 'id' => $page->id]);
@endphp
@push('lab-head')
    @vite('resources/js/lab-story.js')
@endpush
<div class="lab-trade" data-lab-trade data-replay="{{ $replayUrl }}" data-mode="{{ $challenge ? 'ask' : 'told' }}">
    <x-tg.lab-top><span>{{ $page->marketName }}: {{ \Illuminate\Support\Str::before($page->tag->label, ' · education only') }}</span></x-tg.lab-top>

    <div class="lab-trade-head">
        <a class="lab-icon" href="{{ $back }}" aria-label="Back to {{ $page->name }}">←</a>
        <span class="lab-trade-t"><b>{{ $page->name }}</b>
            <span class="m3">{{ $challenge ? 'Would you take it? · a real past trade' : ($paper ? 'Paper' : 'Backtest').' · '.$at->format('j M Y, H:i').' IST · '.($trade->side === 'long' ? '▲ long' : '▼ short') }}</span></span>
        <span class="lab-pager" aria-label="Trade {{ $n }} of {{ $of }}">
            @if ($prev)<a class="lab-icon" href="{{ $prev }}" aria-label="Previous trade">‹</a>@else<span class="lab-icon off" aria-hidden="true">‹</span>@endif
            <span class="mono">{{ $n }}/{{ $of }}</span>
            @if ($next)<a class="lab-icon" href="{{ $next }}" aria-label="Next trade">›</a>@else<span class="lab-icon off" aria-hidden="true">›</span>@endif
        </span>
    </div>

    <main class="lab-trade-body">
        <section class="lab-trade-chart" wire:ignore>
            <div class="lab-trade-bar" role="toolbar" aria-label="Chart">
                <span class="lab-seg" role="group" aria-label="Timeframe">
                    @foreach (['1M', '3M', '5M', '15M', '1H'] as $tf)
                        <button type="button" data-tf="{{ $tf }}" aria-pressed="false">{{ $tf }}</button>
                    @endforeach
                </span>
                <span class="lab-seg">
                    <button type="button" id="play" class="pri">▶ Play</button>
                    <button type="button" id="speed" value="4" aria-label="Play speed">1×</button>
                </span>
            </div>
            <div id="chartwrap" class="lab-chartwrap">
                <div id="chart"></div><canvas id="storyfg" aria-hidden="true"></canvas>
                <div id="lab-tip" class="lab-tip" role="tooltip" hidden></div>
                <div id="lab-cover" class="lab-cover">Opening the story…</div>
            </div>
            <div id="lab-ask" class="lab-ask" hidden>
                <p><b>Paused at the setup.</b> The rule's steps so far are on the chart. Would you take this trade?</p>
                <div class="lab-row"><button type="button" class="lab-btn pri" data-choice="take">✓ Take it</button><button type="button" class="lab-btn" data-choice="skip">✗ Skip it</button></div>
            </div>
            <p id="lab-said" class="m2" role="status"></p>
        </section>
        <aside class="panel storypanel lab-storypanel" id="storypanel" wire:ignore hidden aria-label="The trade's story"></aside>
    </main>

    <footer class="lab-foot"><x-tg.lab-tag :tag="$page->tag" :until="$page->shownUntil" /> {{ $page->tag->disclaimer }} The story is the strategy's own record of the trade, as its rule saw it. Charts: <a href="https://www.tradingview.com/" rel="noopener" target="_blank">TradingView Lightweight Charts</a>.</footer>
</div>
