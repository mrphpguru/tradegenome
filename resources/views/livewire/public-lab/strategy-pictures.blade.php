@php
    $src = fn ($f) => route('publiclab.picture', ['market' => $page->marketKey, 'id' => $page->id, 'file' => basename($f)]);
    $play = fn ($g) => route('publiclab.trade', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => $g['entry_ms'], 'at' => $g['at_ms'] ?? null]);
    $back = route('publiclab.strategy', ['market' => $page->marketKey, 'id' => $page->id]);
    $slides = $story['slides'];
    $pair = $story['win'] && $story['loss'];
    $count = count($slides) + ($pair ? 1 : 0);
    $firstOf = [];
    foreach ($slides as $i => $g) {
        $firstOf[$g['part']] ??= $i;
    }
@endphp
<div class="lab-pics" data-lab-pics>
    <x-tg.lab-top><span>{{ $page->marketName }}: {{ \Illuminate\Support\Str::before($page->tag->label, ' · education only') }}</span></x-tg.lab-top>

    <div class="lab-trade-head">
        <a class="lab-icon" href="{{ $back }}" aria-label="Back to {{ $page->name }}">←</a>
        <span class="lab-trade-t"><b>{{ $page->name }}: the rule in {{ $count }} pictures</b>
            <span class="m3">Real moments from past trades · {{ $page->marketName }}@if ($page->timeframe) · {{ $page->timeframe }}@endif</span></span>
        <span class="lab-pager lab-narrow-only" aria-live="polite"><button type="button" class="lab-icon" data-track-prev aria-label="Previous picture">‹</button><span class="mono" data-track-at>1/{{ $count }}</span><button type="button" class="lab-icon" data-track-next aria-label="Next picture">›</button></span>
    </div>

    <main class="lab-track" data-track tabindex="0" aria-label="The rule in pictures, swipe or use the arrows">
        @foreach ($slides as $i => $g)
            <figure class="lab-slide" @if ($firstOf[$g['part']] === $i) id="{{ $g['part'] }}" @endif data-slide>
                <figcaption class="lab-slide-h"><span class="lab-badge only">{{ $i + 1 }} of {{ $count }}</span> <b>{{ $g['heading'] }}</b>@isset($g['result'])<span class="m3"> · {{ $g['result'] === 'win' ? 'a winning trade' : 'a losing trade' }}</span>@endisset</figcaption>
                <a href="{{ $src($g['light']) }}" class="lt" target="_blank" rel="noopener" title="Open full size"><img src="{{ $src($g['light']) }}" alt="{{ $g['caption'] ?? $g['heading'] }}" width="{{ $g['w'] ?? 800 }}" height="{{ $g['h'] ?? 450 }}" @if ($i > 1) loading="lazy" @endif></a>
                <a href="{{ $src($g['dark']) }}" class="dk" target="_blank" rel="noopener" title="Open full size"><img src="{{ $src($g['dark']) }}" alt="{{ $g['caption'] ?? $g['heading'] }}" width="{{ $g['w'] ?? 800 }}" height="{{ $g['h'] ?? 450 }}" @if ($i > 1) loading="lazy" @endif></a>
                @if ($g['caption'] ?? null)<p class="m2">{{ $g['caption'] }}</p>@endif
                @if ($g['rule'])<p class="lab-slide-rule"><b>The rule:</b> {{ $g['rule'] }}</p>@endif
                <a class="lab-btn" href="{{ $play($g) }}">▶ Play this trade from here</a>
            </figure>
        @endforeach

        @if ($pair)
            <figure class="lab-slide lab-slide-pair" id="win-vs-loss" data-slide>
                <figcaption class="lab-slide-h"><span class="lab-badge only">{{ $count }} of {{ $count }}</span> <b>Same rule: one win, one loss</b></figcaption>
                <div class="lab-pair">
                    @foreach (['win' => $story['win'], 'loss' => $story['loss']] as $kind => $g)
                        <div>
                            <span class="lab-badge {{ $kind === 'win' ? 'yes' : 'no' }}">{{ $kind === 'win' ? 'A win' : 'A stop-out' }}</span>
                            <a href="{{ $src($g['light']) }}" class="lt" target="_blank" rel="noopener"><img src="{{ $src($g['light']) }}" alt="{{ $g['caption'] ?? '' }}" loading="lazy" width="{{ $g['w'] ?? 800 }}" height="{{ $g['h'] ?? 450 }}"></a>
                            <a href="{{ $src($g['dark']) }}" class="dk" target="_blank" rel="noopener"><img src="{{ $src($g['dark']) }}" alt="{{ $g['caption'] ?? '' }}" loading="lazy" width="{{ $g['w'] ?? 800 }}" height="{{ $g['h'] ?? 450 }}"></a>
                            @if ($g['caption'] ?? null)<p class="m2">{{ $g['caption'] }}</p>@endif
                            <a class="lab-btn" href="{{ $play($g) }}">▶ Play it</a>
                        </div>
                    @endforeach
                </div>
                <p class="m2">The rule is the same in both. Only what price did next differs, which is why a test needs many trades and not one picture.</p>
            </figure>
        @endif
    </main>

    <div class="lab-row lab-pics-end">
        <a class="lab-btn pri" href="{{ $back }}">📋 The full rules and the test</a>
        <button type="button" class="lab-btn" data-copy="{{ route('publiclab.pictures', ['market' => $page->marketKey, 'id' => $page->id]) }}">↗ Copy link</button>
    </div>
    <footer class="lab-foot"><x-tg.lab-tag :tag="$page->tag" :until="$page->shownUntil" /> {{ $page->tag->disclaimer }} Pictures are past trades drawn from the published data; they show how the rule works, not what comes next. <x-tg.lab-links /></footer>
</div>
