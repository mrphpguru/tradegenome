{{-- Method. Expects $profile, $tfLabel. Optional $dense (single internal column, e.g. beside the diagram). --}}
@php $methodCols = ($dense ?? false) ? '' : 'sm:grid-cols-2'; @endphp
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h2 class="text-sm font-semibold text-slate-900">Method</h2>
    <div class="mt-2 flex items-baseline gap-2">
        <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Timeframe</span>
        <span class="text-sm text-slate-600">{{ $tfLabel }}</span>
    </div>
    @if ($profile->requiredIndicators() || $profile->requiredPriceAction())
        <div class="mt-3 flex flex-wrap gap-1.5">
            @foreach (array_merge($profile->requiredIndicators(), $profile->requiredPriceAction()) as $need)
                <span class="rounded bg-primary-50 px-2 py-0.5 text-xs font-medium text-primary-700">{{ $need }}</span>
            @endforeach
        </div>
    @endif
    <div class="mt-3 grid grid-cols-1 gap-4 {{ $methodCols }}">
        @foreach ([
            'Setup' => $profile->setupRules(),
            'Entry — long' => $profile->entryLong(),
            'Entry — short' => $profile->entryShort(),
            'Confirmation' => $profile->confirmationRules(),
            'Avoid if' => $profile->filtersAvoidIf(),
        ] as $label => $items)
            @if ($items)
                <div>
                    <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $label }}</h3>
                    <ul class="mt-1 space-y-1 text-sm text-slate-600">
                        @foreach ($items as $item)
                            <li class="flex gap-2"><span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-slate-300"></span>{{ $item }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endforeach
    </div>
</section>
