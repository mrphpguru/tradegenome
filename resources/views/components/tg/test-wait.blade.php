{{-- The backtest waiting screen (mockup 127, owner 26 Dec 2026): the logo's eye reads the strategy's trades, drawn by
     components/tg/wait.blade.php from what the test really reported (TestRunProgress). The page around it polls and loads the script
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
<x-tg.wait {{ $attributes }} :title="$title" :sub="$sub" :draw="$p['draw']" :tips="$done ? [] : $tips" foot="You can leave this page. The test goes on, and the result waits here." />
