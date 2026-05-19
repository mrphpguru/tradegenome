@php
    /** @var list<\App\Domain\Insights\Cards\InsightCard> $cards */
@endphp

<div>
    @if (! empty($cards))
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="border-b border-slate-100 px-6 py-4">
                <div class="flex items-center gap-2">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-sky-500"><path fill-rule="evenodd" d="M9 2a1 1 0 011 1v1a6 6 0 014.546 9.764l.66 1.585a1 1 0 11-1.846.768l-.553-1.327A5.97 5.97 0 0110 16a5.97 5.97 0 01-1.807-.21l-.553 1.327a1 1 0 01-1.846-.768l.66-1.585A6 6 0 018 4V3a1 1 0 011-1zM6 10a4 4 0 108 0 4 4 0 00-8 0z" clip-rule="evenodd"/></svg>
                    <h2 class="text-base font-semibold text-slate-900">Context for this trade</h2>
                </div>
                <p class="mt-1 text-xs text-slate-500">Observations comparing this execution to your recent history. Descriptive only — your call what they mean.</p>
            </header>

            <ul class="divide-y divide-slate-100">
                @foreach ($cards as $card)
                    @include('livewire.insights.partials.card', ['card' => $card])
                @endforeach
            </ul>
        </section>
    @endif
</div>
