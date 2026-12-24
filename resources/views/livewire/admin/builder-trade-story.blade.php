{{-- One tested trade's Story (owner 24 Dec 2026), made by Sentinel's builder job and drawn by the lab's Story host. --}}
<div class="space-y-4" @if (in_array($state, ['asking', 'making'], true)) wire:poll.750ms="tick" @endif wire:init="tick">
    @vite('resources/js/lab-story.js')
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="story-h">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/50 px-5 py-3">
            <h1 id="story-h" class="text-sm font-semibold text-slate-900">{{ $name }} · signal {{ $when }}</h1>
            <a href="{{ url()->previous() }}" class="text-xs text-slate-500 underline">Back</a>
        </div>
        <div class="space-y-3 px-4 py-3">
            <p class="text-sm text-slate-600" role="status">
                @if ($state === 'failed') {{ $note }}
                @elseif ($state === 'shown') The trade as the rule saw it: its own lines on the chart, the values that decided each step.
                @else Making this trade's story from our candles… usually a few seconds.
                @endif
            </p>
            @include('livewire.admin.partials.story-chart', ['cover' => 'Making this trade\'s story…'])
        </div>
    </section>
</div>
