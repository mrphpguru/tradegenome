{{-- The one waiting screen for long jobs (mockup 127): the logo's eye reads what the job really reported, drawn by
     resources/js/test-wait.js from data-test-wait. Used by a backtest (test-wait) and by "Find a better version". The page polls
     and loads the script itself: @@vite('resources/js/test-wait.js') (a script that a poll adds never runs).
     share: 0 to 100 of this step, or null; tips: [[title, text], …], none = finished. --}}
@props(['title', 'sub' => '', 'draw', 'tips' => [], 'foot' => '', 'share' => null, 'label' => 'The TradeGenome eye reads your trades one by one and colours each by its result.'])
<div {{ $attributes->merge(['class' => 'tg-wait']) }} data-test-wait="{{ json_encode($draw) }}">
    <div role="status">
        <h3>{{ $title }}</h3>
        <p class="tg-wait-sub">{{ $sub }}</p>
    </div>
    <div wire:ignore>
        <canvas data-tw="canvas" role="img" aria-label="{{ $label }}"></canvas>
        <p class="tg-wait-brand">trade<b>Genome</b></p>
        <p class="tg-wait-count"><span><b data-tw="count"></b><span data-tw="of"></span></span><span data-tw="day"></span></p>
    </div>
    @if ($share !== null)<div class="tg-wait-bar" role="progressbar" aria-label="{{ $title }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $share }}"><i style="width: {{ $share }}%"></i></div>@endif
    @if ($tips !== [])
        <div class="tg-wait-tip" wire:ignore x-data="{ i: 0, tips: @js($tips) }" x-init="const t = setInterval(() => $el.isConnected ? i = (i + 1) % tips.length : clearInterval(t), 9000)">
            <b x-text="tips[i][0]">{{ $tips[0][0] }}</b><span x-text="tips[i][1]">{{ $tips[0][1] }}</span>
        </div>
        <p class="tg-wait-foot">{{ $foot }}</p>
    @endif
</div>
