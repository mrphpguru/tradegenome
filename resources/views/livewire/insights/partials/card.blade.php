@php
    /** @var \App\Domain\Insights\Cards\InsightCard $card */
@endphp

<li class="px-6 py-4">
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold text-slate-800">{{ $card->title }}</p>
            <p class="mt-1 text-sm text-slate-700">{{ $card->observation }}</p>
        </div>
        @if ($card->sufficientSample)
            <span class="shrink-0 inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-emerald-700 ring-1 ring-emerald-100">
                n={{ $card->baseline->sampleSize }}
            </span>
        @else
            <span class="shrink-0 inline-flex items-center rounded-full bg-slate-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-slate-500 ring-1 ring-slate-200" title="Baseline needs at least {{ $card->minSampleSize }} samples on each side">
                n={{ $card->baseline->sampleSize }} · need {{ $card->minSampleSize }}
            </span>
        @endif
    </div>
</li>
