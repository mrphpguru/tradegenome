{{-- The backtest waiting screen (mockup 127, owner 26 Dec 2026): the logo's eye reads the strategy's trades, drawn by
     resources/js/test-wait.js from what the test really reported (TestRunProgress). The page around it polls and loads the script
     itself: @@vite('resources/js/test-wait.js') (a script that a poll adds never runs). --}}
@props(['run', 'market', 'name' => ''])
@php
    $p = \App\Domain\Strategy\Support\TestRunProgress::of($run);
    $done = $p['phase'] === 'done';
    [$title, $sub] = match ($p['phase']) {
        'queued' => ['Saved ✓ Waiting for the T40', \App\Domain\Strategy\Support\TestRunProgress::startsWhen($run)],
        'reading' => ['Reading '.$market.' prices', $p['day'] ? 'Now at '.$p['day'].'.' : 'From our own data, minute by minute.'],
        'trades' => ['Taking each trade by your rule', $name],
        'checking' => ['Skill or luck?', 'The same trades at 1,000 random times'.($p['share'] ? ', '.$p['share'].'% done.' : '.')],
        default => ['Your result is ready', $name],
    };
    $tips = [
        ['Costs are already counted', 'Brokerage, taxes and exchange charges are taken from every trade before you see the result.'],
        ['A high win rate can hide one big loss', 'Look at the average loss beside the share of wins.'],
        ['One good month can carry a whole test', 'See if the profit is spread over the months or comes from a few days.'],
        ['A rule can fit old days by luck', 'Paper trading on new days shows if it holds.'],
    ];
@endphp
<div {{ $attributes->merge(['class' => 'tg-wait']) }} data-test-wait="{{ json_encode($p['draw']) }}">
    <div role="status">
        <h3>{{ $title }}</h3>
        <p class="tg-wait-sub">{{ $sub }}</p>
    </div>
    <div wire:ignore>
        <canvas data-tw="canvas" role="img" aria-label="The TradeGenome eye reads your trades one by one and colours each by its result."></canvas>
        <p class="tg-wait-brand">trade<b>Genome</b></p>
        <p class="tg-wait-count"><span><b data-tw="count"></b><span data-tw="of"></span></span><span data-tw="day"></span></p>
    </div>
    @unless ($done)
        <div class="tg-wait-tip" wire:ignore x-data="{ i: 0, tips: @js($tips) }" x-init="const t = setInterval(() => $el.isConnected ? i = (i + 1) % tips.length : clearInterval(t), 9000)">
            <b x-text="tips[i][0]">{{ $tips[0][0] }}</b><span x-text="tips[i][1]">{{ $tips[0][1] }}</span>
        </div>
        <p class="tg-wait-foot">You can leave this page. The test goes on, and the result waits here.</p>
    @endunless
</div>
