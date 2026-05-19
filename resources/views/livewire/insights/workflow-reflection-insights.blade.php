<div>
    @if (! empty($cards))
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="border-b border-slate-100 px-6 py-4">
                <div class="flex items-center gap-2">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-sky-500"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm.75-13a.75.75 0 00-1.5 0v5c0 .2.08.39.22.53l3 3a.75.75 0 101.06-1.06l-2.78-2.78V5z" clip-rule="evenodd"/></svg>
                    <h2 class="text-base font-semibold text-slate-900">Workflow rhythm — last 7 days</h2>
                </div>
                <p class="mt-1 text-xs text-slate-500">Operational pace, not behavioral judgment. Numbers describe form usage and timing only.</p>
            </header>

            <ul class="divide-y divide-slate-100">
                @foreach ($cards as $card)
                    @include('livewire.insights.partials.card', ['card' => $card])
                @endforeach
            </ul>
        </section>
    @endif
</div>
