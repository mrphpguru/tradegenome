@php
    $back = route('publiclab.strategy', ['market' => $page->marketKey, 'id' => $page->id]);
@endphp
@push('lab-head')
    @if ($session)@vite('resources/js/lab-story.js')@endif
@endpush
<div class="lab-trade" @if ($session) data-lab-trade data-replay="{{ $dataUrl }}" data-mode="told" data-card='@json($card)' @endif>
    <x-tg.lab-top><span>{{ $page->marketName }}: session replay · shown 1 day late</span></x-tg.lab-top>

    <div class="lab-trade-head">
        <a class="lab-icon" href="{{ $back }}" aria-label="Back to {{ $page->name }}">←</a>
        <span class="lab-trade-t"><b>📺 {{ $page->name }}</b>
            <span class="m3">{{ $title ?? 'Session replay' }}</span></span>
        @if ($session)
            <span class="lab-pager" aria-label="Sessions">
                @if ($older)<a class="lab-icon" href="{{ $older }}" aria-label="Earlier session">‹</a>@else<span class="lab-icon off" aria-hidden="true">‹</span>@endif
                <span class="mono">{{ count($dates) - array_search($session['date'], $dates, true) }}/{{ count($dates) }}</span>
                @if ($newer)<a class="lab-icon" href="{{ $newer }}" aria-label="Later session">›</a>@else<span class="lab-icon off" aria-hidden="true">›</span>@endif
            </span>
        @endif
    </div>

    <main class="lab-trade-body">
        @if ($session)
            <section class="lab-trade-chart" wire:ignore>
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
                        <button type="button" id="lab-details" class="lab-btn lab-details" hidden disabled>📋 Details</button>
                        <span id="lab-point" class="lab-point" hidden></span>
                    </span>
                </div>
                <div id="chartwrap" class="lab-chartwrap">
                    <div id="chart"></div><canvas id="storyfg" aria-hidden="true"></canvas>
                    <div id="lab-tip" class="lab-tip" role="tooltip" hidden></div>
                    <div id="lab-cover" class="lab-cover">Opening the session…</div>
                    <div id="lab-end" class="lab-end" role="status" hidden><span id="lab-end-text" class="lab-end-t"></span></div>
                </div>
                <div id="lab-ask" hidden></div>
                <p id="lab-said" class="m2" role="status">{{ $session['words'] ?? '' }}</p>
                @if ($trades)
                    <div class="lab-row lab-gap">
                        @foreach ($trades as $t)
                            @if (! empty($t['entry_ms']) && $page->replayable((int) $t['entry_ms']))
                                <a class="lab-btn pri" href="{{ route('publiclab.trade', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => (int) $t['entry_ms']]) }}">▶ Play this session's trade{{ isset($t['r']) ? ' ('.(($t['r'] > 0 ? '+' : '').number_format((float) $t['r'], 2)).'R)' : '' }}</a>
                            @endif
                        @endforeach
                    </div>
                @endif
            </section>
            <aside class="panel storypanel lab-storypanel" id="storypanel" wire:ignore hidden aria-label="The session's steps"></aside>
        @else
            <section class="lab-card"><p class="lab-empty">No finished session to replay yet. Sessions appear here a day after they end.</p></section>
        @endif
    </main>

    @if ($next)
        <section class="lab-card lab-next" x-data="{ t: {{ $next->getTimestampMs() }}, left: '' }"
                 x-init="const f = () => { const s = Math.max(0, Math.floor((t - Date.now()) / 1000)); left = s ? `${Math.floor(s / 3600)} h ${Math.floor(s % 3600 / 60)} min` : 'now'; }; f(); setInterval(f, 30000)">
            <p><b>Next session:</b> {{ $next->timezone('Asia/Kolkata')->format('D j M, g:i A') }} IST · starts in <span x-text="left"></span>.</p>
            <p class="m3">Its replay appears here the day after it ends. We never show a session while it runs: education only, no signals.</p>
        </section>
    @endif

    <x-tg.lab-overlay id="tradecard" title="Session" kind="drawer" :static="true"><div id="lab-card" aria-live="polite"></div></x-tg.lab-overlay>

    <footer class="lab-foot"><x-tg.lab-tag :tag="$page->tag" :until="$page->shownUntil" /> {{ $page->tag->disclaimer }} A past session replayed as the rule saw it, shown a day late. Charts: <a href="https://www.tradingview.com/" rel="noopener" target="_blank">TradingView Lightweight Charts</a>. <x-tg.lab-links /></footer>
</div>
