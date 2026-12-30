{{-- One tested trade's Story (owner 24 Dec 2026), made by Sentinel's builder job; played by hand since mockup 131.
     30 Dec 2026 (owner: "Make this page usable"): the result first, the chart next, each fact once. --}}
<div class="space-y-2" @if (in_array($state, ['asking', 'making'], true)) wire:poll.750ms="tick" @endif wire:init="tick">
    @vite('resources/js/lab-story.js')
    <header class="tg-play-head">
        @if ($nav && $nav['prev'])<a href="{{ $nav['prev'] }}" aria-label="Trade {{ $nav['i'] - 1 }}">‹</a>@else<span></span>@endif
        <div>
            @if ($result)
                <h1>{{ $result['what'] }} <span class="{{ $result['tone'] }}">{{ $result['value'] }}</span></h1>
                <p><span title="{{ $when }}">{{ $day }} · {{ $nav['i'] }} of {{ $nav['n'] }} ·&nbsp;</span><a href="{{ $back }}" title="{{ $name }}"><span class="full">{{ $name }}</span><span class="short">strategy</span></a></p>
            @else
                <h1>{{ $when }}</h1>
                <p><a href="{{ $back }}">{{ $name }}</a>@if ($nav)<span>&nbsp;· {{ $nav['i'] }} of {{ $nav['n'] }}</span>@endif</p>
            @endif
        </div>
        @if ($nav && $nav['next'])<a href="{{ $nav['next'] }}" aria-label="Trade {{ $nav['i'] + 1 }}">›</a>@else<span></span>@endif
    </header>
    @include('livewire.admin.partials.story-player', ['charges' => $charges, 'cover' => $long ? 'Reading weeks of option prices for this trade. The first time takes up to half a minute.' : 'Making this trade\'s story…'])
    @if ($state === 'shown' && $contract !== '')<p class="text-sm text-slate-600">The chart: {{ $contract }}.</p>@endif
</div>
