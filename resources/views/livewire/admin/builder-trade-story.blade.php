{{-- One tested trade's Story (owner 24 Dec 2026), made by Sentinel's builder job and drawn by the lab's Story host. --}}
<div class="space-y-4" @if (in_array($state, ['asking', 'making'], true)) wire:poll.750ms="tick" @endif wire:init="tick">
    @vite('resources/js/lab-story.js')
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="story-h">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/50 px-5 py-3">
            <h1 id="story-h" class="text-sm font-semibold text-slate-900">{{ $name }} · signal {{ $when }}</h1>
            <a href="{{ url()->previous() }}" class="text-xs text-slate-500 underline">‹ Back to the {{ $nav ? strtolower($nav['what']) : 'list' }}</a>
        </div>
        @if ($nav)
            {{-- mockup 121: the trade's place in its test, with the trades either side --}}
            <nav class="flex items-center justify-between gap-2 border-b border-slate-100 px-5 py-2 text-xs" aria-label="Trades of this test">
                @if ($nav['prev'])<a href="{{ $nav['prev'] }}" class="text-slate-600 underline">‹ Trade {{ $nav['i'] - 1 }}</a>@else<span></span>@endif
                <span class="font-semibold text-slate-700">Trade {{ $nav['i'] }} of {{ $nav['n'] }} · {{ $nav['what'] }}</span>
                @if ($nav['next'])<a href="{{ $nav['next'] }}" class="text-slate-600 underline">Trade {{ $nav['i'] + 1 }} ›</a>@else<span></span>@endif
            </nav>
        @endif
        <div class="space-y-3 px-4 py-3">
            <p class="text-sm text-slate-600" role="status">
                @if ($state === 'failed') {{ $note }}
                @elseif ($state === 'shown') @if ($contract !== '')The day on the chart: {{ $contract }}. Only the rule's own steps are marked.@else The trade as the rule saw it: its own lines on the chart, the values that decided each step.@endif
                @else Making this trade's story from our candles… usually a few seconds.
                @endif
            </p>
            @include('livewire.admin.partials.story-chart', ['cover' => 'Making this trade\'s story…'])
        </div>
    </section>
</div>
