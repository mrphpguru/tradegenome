{{-- One tested trade's Story (owner 24 Dec 2026), made by Sentinel's builder job; played by hand since mockup 131.
     30 Dec 2026 (owner: "Make this page usable"): the result first, the chart next, each fact once. Later that day
     ("Chart we need full page as we have sentinel"): one thin line instead of the site's header and menu (app.css), chart edge to edge. --}}
<div @if (in_array($state, ['asking', 'making'], true)) wire:poll.750ms="tick" @endif wire:init="tick">
    @vite('resources/js/lab-story.js')
    <header class="tg-play-head" x-data x-init="sidebarOpen = false">
        <button type="button" x-on:click="sidebarOpen = !sidebarOpen" aria-label="Menu">☰</button>
        <div>
            @if ($result)
                <h1><span class="what">{{ $result['what'] }}</span> <span class="val {{ $result['tone'] }}">{{ $result['value'] }}</span></h1>
            @else
                <h1>{{ $when }}</h1>
            @endif
            <p>@if ($result)<span title="{{ $when }}">{{ $day }} ·&nbsp;</span>@endif<a href="{{ $back }}" title="{{ $name }}"><span class="full">{{ $name }}</span><span class="short">strategy</span></a>@if ($state === 'shown' && $contract !== '')<span class="full">&nbsp;· {{ $contract }}</span>@endif</p>
        </div>
        @if ($nav)
            <nav aria-label="Trades of this test">
                @if ($nav['prev'])<a href="{{ $nav['prev'] }}" aria-label="Trade {{ $nav['i'] - 1 }}">‹</a>@else<span class="off">‹</span>@endif
                <span title="{{ $nav['what'] }}">{{ $nav['i'] }} of {{ $nav['n'] }}</span>
                @if ($nav['next'])<a href="{{ $nav['next'] }}" aria-label="Trade {{ $nav['i'] + 1 }}">›</a>@else<span class="off">›</span>@endif
            </nav>
        @endif
        <button type="button" class="panel" id="ps-panel" aria-pressed="true" aria-label="Side panel" title="Show or fold away the side panel">◨</button>
        <button type="button" class="theme" onclick="window.tgTheme.toggle()" aria-label="Dark or light">◐</button>
    </header>
    @include('livewire.admin.partials.story-player', ['charges' => $charges, 'cover' => $long ? 'Reading weeks of option prices for this trade. The first time takes up to half a minute.' : 'Making this trade\'s story…'])
</div>
