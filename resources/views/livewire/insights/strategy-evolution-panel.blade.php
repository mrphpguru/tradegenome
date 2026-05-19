@php
    /** @var list<\App\Domain\Insights\Cards\InsightCard> $cards */
@endphp

<div>
    @if (! empty($cards))
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="border-b border-slate-100 px-6 py-4">
                <div class="flex items-center gap-2">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-sky-500"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM7 7a1 1 0 011-1h.01a1 1 0 110 2H8a1 1 0 01-1-1zm0 4a1 1 0 011-1h4a1 1 0 110 2H8a1 1 0 01-1-1z" clip-rule="evenodd"/></svg>
                    <h2 class="text-base font-semibold text-slate-900">How this strategy has evolved</h2>
                </div>
                <p class="mt-1 text-xs text-slate-500">Per-version contrasts across recent trading activity. Descriptive only — your call what they mean.</p>
            </header>

            <ul class="divide-y divide-slate-100">
                @foreach ($cards as $card)
                    @include('livewire.insights.partials.card', ['card' => $card])
                @endforeach
            </ul>
        </section>
    @endif
</div>
