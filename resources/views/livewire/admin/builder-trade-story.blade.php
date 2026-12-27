{{-- One tested trade's Story (owner 24 Dec 2026), made by Sentinel's builder job; played by hand since mockup 131. --}}
<div class="space-y-2" @if (in_array($state, ['asking', 'making'], true)) wire:poll.750ms="tick" @endif wire:init="tick">
    @vite('resources/js/lab-story.js')
    <header class="tg-play-head">
        @if ($nav && $nav['prev'])<a href="{{ $nav['prev'] }}" aria-label="Trade {{ $nav['i'] - 1 }}">‹</a>@else<span></span>@endif
        <div>
            <h1>{{ $when }}</h1>
            <p><a href="{{ $back }}">{{ $name }}</a>@if ($nav) · Trade {{ $nav['i'] }} of {{ $nav['n'] }} · {{ $nav['what'] }}@endif</p>
        </div>
        @if ($nav && $nav['next'])<a href="{{ $nav['next'] }}" aria-label="Trade {{ $nav['i'] + 1 }}">›</a>@else<span></span>@endif
    </header>
    @include('livewire.admin.partials.story-player', ['cover' => $long ? 'Reading weeks of option prices for this trade. The first time takes up to half a minute.' : 'Making this trade\'s story…'])
    <p class="text-sm text-slate-600" role="status">
        @if ($state === 'failed') {{ $note }}
        @elseif ($state === 'shown') @if ($contract !== '')The day on the chart: {{ $contract }}. Only the rule's own steps are marked.@else The trade as the rule saw it: only its own steps are marked.@endif
        @else @if ($long)Reading weeks of option prices for this trade. The first time takes up to half a minute; after that it opens at once.@else Making this trade's story from our candles… usually a few seconds.@endif
        @endif
    </p>
</div>
