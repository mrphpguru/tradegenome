@props(['home' => false])
{{-- The public lab's top bar and tag strip (mockup 111 v2). --}}
<header class="lab-top">
    <a class="logo" href="{{ route('publiclab.home') }}">TradeGenome <span>Lab</span></a>
    <nav aria-label="Lab">
        <a class="lab-btn q" href="{{ route('publiclab.home') }}">🏆 Leaderboard</a>
        <a class="lab-btn q" href="{{ route('publiclab.faceoff') }}">🥊 Face-off</a>
        <a class="lab-btn q" href="{{ route('publiclab.learn.index') }}">📚 Learn</a>
        @if ($home)
            <button type="button" class="lab-btn q" data-open="queue">🗳 Request a test</button>
        @else
            <a class="lab-btn q" href="{{ route('publiclab.home', ['open' => 'queue']) }}">🗳 Request a test</a>
        @endif
        <button type="button" class="lab-btn q" data-open="how">How we test</button>
    </nav>
    <span class="me">
        <button type="button" class="lab-chip lab-menu" data-open="menu" aria-label="Lab menu">☰ Lab</button>
        <button type="button" class="lab-chip" data-theme-toggle aria-label="Light or dark">◐</button>
    </span>
</header>
<div class="lab-strip"><span>📚 Education only · no buy or sell calls · no signals</span>{{ $slot }}<button type="button" class="lab-link" data-open="how">How we test</button></div>

<x-tg.lab-overlay id="menu" title="TradeGenome Lab">
    <div class="lab-stack">
        <a class="lab-btn" href="{{ route('publiclab.home') }}">🏆 Leaderboard</a>
        <a class="lab-btn" href="{{ route('publiclab.faceoff') }}">🥊 Face-off</a>
        <a class="lab-btn" href="{{ route('publiclab.learn.index') }}">📚 Learn</a>
        <a class="lab-btn" href="{{ route('publiclab.home', ['open' => 'queue']) }}">🗳 Request a test</a>
        <button type="button" class="lab-btn" data-open="how">How we test</button>
        <a class="lab-btn" href="{{ route('publiclab.info', ['page' => 'privacy']) }}">Privacy</a>
        <a class="lab-btn" href="{{ route('publiclab.info', ['page' => 'terms']) }}">Terms</a>
        <a class="lab-btn" href="{{ route('publiclab.info', ['page' => 'contact']) }}">Contact and takedown</a>
    </div>
</x-tg.lab-overlay>

<x-tg.lab-overlay id="how" title="How we test">
    <ol class="rules">
        <li>Rules written as numbered steps first, open to public review.</li>
        <li>Real 1-minute data, fees and slippage included.</li>
        <li>Compared with random entries at the same risk.</li>
        <li>Learning months, check months and sealed months kept apart.</li>
        <li>The same rules on a second market.</li>
        <li>Then a public paper record: shown 1 day late; Indian markets 30+ days late (<a href="{{ config('public_lab.rule_link') }}" rel="noopener" target="_blank">SEBI education rule</a>).</li>
    </ol>
    <p class="lab-note">Education only: no buy or sell calls, no signals, no paid alerts, no copy trading. We test rules as written, never judge people. A creator can ask us to remove their quote and link.</p>
</x-tg.lab-overlay>
