<div class="space-y-4">
    {{-- Header + controls --}}
    <div class="rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900">Validation Lab <span class="text-slate-400">· Price Structure</span></h1>
                <p class="text-xs text-slate-500">Prove the engine on real data before anything consumes it. Backfill:
                    <code class="rounded bg-slate-100 px-1">php artisan structure:build {{ $symbol }} {{ $timeframe }} --recent=3000</code></p>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route('structure.compare') }}" wire:navigate class="rounded-md border border-slate-200 px-2.5 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-50">Compare versions →</a>
                <select wire:model.live="symbol" class="rounded-md border-slate-300 text-sm">
                    @foreach ($symbols as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach
                </select>
                <select wire:model.live="timeframe" class="rounded-md border-slate-300 text-sm">
                    @foreach ($timeframes as $t)<option value="{{ $t }}">{{ $t }}</option>@endforeach
                </select>
            </div>
        </div>
    </div>

    {{-- Chart (JS-owned; kept out of Livewire's DOM morphing) --}}
    <div class="rounded-2xl border border-slate-200 bg-[#020617] p-1 shadow-sm"
         wire:ignore
         x-data="structureValidator({ symbol: @js($symbol), timeframe: @js($timeframe) })"
         @structure-reload.window="pick($event.detail.symbol, $event.detail.timeframe)"
         @fact-focus.window="focus($event.detail)">
        <div x-ref="chart" class="h-[420px] w-full"></div>
    </div>

    {{-- Detector statistics (Priority 3) --}}
    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-100 px-4 py-2 text-sm font-semibold text-slate-900">Detector statistics</div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-400">
                    <tr>
                        <th class="px-3 py-2 text-left">Fact type</th><th class="px-3 py-2">Ver</th>
                        <th class="px-3 py-2 text-right">Generated</th><th class="px-3 py-2 text-right">Reviewed</th>
                        <th class="px-3 py-2 text-right">Correct</th><th class="px-3 py-2 text-right">Incorrect</th>
                        <th class="px-3 py-2 text-right">Borderline</th><th class="px-3 py-2 text-right">Pending</th>
                        <th class="px-3 py-2 text-right">Accuracy</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($stats as $row)
                        <tr>
                            <td class="px-3 py-1.5 font-mono text-xs text-slate-700">{{ $row['type'] }}</td>
                            <td class="px-3 py-1.5 text-center text-xs text-slate-400">{{ $row['version'] }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums">{{ number_format($row['generated']) }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums text-slate-500">{{ $row['reviewed'] }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums text-emerald-600">{{ $row['correct'] }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums text-rose-600">{{ $row['incorrect'] }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums text-amber-600">{{ $row['borderline'] }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums text-slate-400">{{ $row['pending'] }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums font-semibold {{ $row['accuracy'] === null ? 'text-slate-300' : ($row['accuracy'] >= 80 ? 'text-emerald-600' : 'text-rose-600') }}">
                                {{ $row['accuracy'] === null ? '—' : $row['accuracy'].'%' }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-3 py-4 text-center text-slate-400">No facts. Backfill this symbol/timeframe first.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-5">
        {{-- Facts table --}}
        <div class="lg:col-span-3 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center gap-2 border-b border-slate-100 px-4 py-2">
                <span class="text-sm font-semibold text-slate-900">Facts</span>
                <select wire:model.live="typeFilter" class="ml-auto rounded-md border-slate-300 text-xs">
                    <option value="">all types</option>
                    @foreach ($types as $t)<option value="{{ $t }}">{{ $t }}</option>@endforeach
                </select>
                <select wire:model.live="verdictFilter" class="rounded-md border-slate-300 text-xs">
                    <option value="">all reviews</option>
                    <option value="pending">pending</option>
                    <option value="correct">correct</option>
                    <option value="incorrect">incorrect</option>
                    <option value="borderline">borderline</option>
                </select>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-400">
                        <tr><th class="px-3 py-2 text-left">Type</th><th class="px-3 py-2">Dir</th><th class="px-3 py-2 text-right">Formed</th><th class="px-3 py-2 text-right">Conf</th><th class="px-3 py-2">Review</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($facts as $fact)
                            @php $rev = $reviews[$fact->fact_id] ?? null; @endphp
                            <tr wire:key="f-{{ $fact->fact_id }}" wire:click="selectFact('{{ $fact->fact_id }}')"
                                class="cursor-pointer hover:bg-primary-50/40 {{ $selectedFactId === $fact->fact_id ? 'bg-primary-50' : '' }}">
                                <td class="px-3 py-1.5 font-mono text-xs text-slate-700">{{ $fact->fact_type->value }}</td>
                                <td class="px-3 py-1.5 text-center text-xs">{{ ['bullish'=>'▲','bearish'=>'▼','neutral'=>'·'][$fact->direction?->value] ?? '' }}</td>
                                <td class="px-3 py-1.5 text-right tabular-nums text-xs text-slate-400">{{ $fact->formed_at_index }}</td>
                                <td class="px-3 py-1.5 text-right tabular-nums text-xs text-slate-400">{{ $fact->confirmed_at_index }}</td>
                                <td class="px-3 py-1.5 text-center">
                                    @if ($rev)
                                        <span class="rounded px-1.5 py-0.5 text-[10px] font-semibold {{ ['correct'=>'bg-emerald-50 text-emerald-700','incorrect'=>'bg-rose-50 text-rose-700','borderline'=>'bg-amber-50 text-amber-700'][$rev->verdict] }}">{{ $rev->verdict }}</span>
                                    @else
                                        <span class="text-[10px] text-slate-300">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{-- Compact pager (custom — the app has no global Livewire pagination theme) --}}
            <div class="flex items-center justify-between border-t border-slate-100 px-3 py-2 text-xs text-slate-500">
                <span>
                    @if ($facts->total() > 0)
                        <span class="font-medium text-slate-700">{{ $facts->firstItem() }}</span>–<span class="font-medium text-slate-700">{{ $facts->lastItem() }}</span> of <span class="font-medium text-slate-700">{{ number_format($facts->total()) }}</span>
                    @else
                        No facts
                    @endif
                </span>
                <div class="flex items-center gap-1">
                    <button wire:click="previousPage" @disabled($facts->onFirstPage())
                        class="rounded-md border border-slate-200 px-2 py-1 font-medium text-slate-600 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">Prev</button>
                    <span class="px-1 tabular-nums">{{ $facts->currentPage() }} / {{ max(1, $facts->lastPage()) }}</span>
                    <button wire:click="nextPage" @disabled(! $facts->hasMorePages())
                        class="rounded-md border border-slate-200 px-2 py-1 font-medium text-slate-600 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">Next</button>
                </div>
            </div>
        </div>

        {{-- Fact Inspector (Priority 1) + Human Validation (Priority 2) --}}
        <div class="lg:col-span-2 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <h2 class="text-sm font-semibold text-slate-900">Fact Inspector</h2>
            @if (! $inspector)
                <p class="mt-4 text-sm text-slate-400">Select a fact to inspect its metadata, graph and lifecycle — and review it.</p>
            @else
                @php $f = $inspector['fact']; @endphp
                <dl class="mt-3 space-y-1 text-xs">
                    @foreach ([
                        'Type' => $f->fact_type->value,
                        'Direction' => $f->direction?->value ?? '—',
                        'Detector' => $f->detector.' · v'.$f->detector_version.' · p'.$f->params_version.' · s'.$f->schema_version,
                        'Formed at' => 'bar '.$f->formed_at_index.($f->formed_at_ts ? ' · '.$f->formed_at_ts : ''),
                        'Confirmed at' => 'bar '.$f->confirmed_at_index.($f->confirmed_at_ts ? ' · '.$f->confirmed_at_ts : ''),
                        'Lifecycle' => $inspector['state'],
                        'Fact ID' => $f->fact_id,
                    ] as $k => $v)
                        <div class="flex gap-2"><dt class="w-24 shrink-0 font-semibold uppercase tracking-wide text-slate-400">{{ $k }}</dt><dd class="break-all font-mono text-slate-700">{{ $v }}</dd></div>
                    @endforeach
                </dl>

                {{-- Graph navigation --}}
                @foreach (['Derived from' => $inspector['derivedFrom'], 'Derived facts' => $inspector['derivedFacts'], 'Lifecycle facts' => $inspector['lifecycle']] as $label => $group)
                    @if ($group->isNotEmpty())
                        <div class="mt-3">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $label }}</p>
                            <div class="mt-1 flex flex-wrap gap-1">
                                @foreach ($group as $g)
                                    <button wire:click="selectFact('{{ $g->fact_id }}')" class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] text-slate-600 hover:bg-primary-100 hover:text-primary-700">{{ $g->fact_type->value }}@{{ $g->formed_at_index }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endforeach

                {{-- JSON payload --}}
                <details class="mt-3">
                    <summary class="cursor-pointer text-[11px] font-semibold uppercase tracking-wide text-slate-400">JSON payload</summary>
                    <pre class="mt-1 max-h-40 overflow-auto rounded bg-slate-900 p-2 text-[10px] leading-relaxed text-slate-200">{{ json_encode(['price_ref' => $f->price_ref, 'attributes' => $f->attributes, 'derivation_run_id' => $f->derivation_run_id, 'lifecycle_of' => $f->lifecycle_of], JSON_PRETTY_PRINT) }}</pre>
                </details>

                {{-- Human review --}}
                <div class="mt-4 border-t border-slate-100 pt-3">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Review</p>
                    <textarea wire:model="comment" rows="2" placeholder="Comment (optional)" class="mt-1 w-full rounded-md border-slate-300 text-xs"></textarea>
                    <div class="mt-2 flex gap-2">
                        <button wire:click="review('correct')" class="flex-1 rounded-md bg-emerald-600 px-2 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">Correct</button>
                        <button wire:click="review('borderline')" class="flex-1 rounded-md bg-amber-500 px-2 py-1.5 text-xs font-semibold text-white hover:bg-amber-600">Borderline</button>
                        <button wire:click="review('incorrect')" class="flex-1 rounded-md bg-rose-600 px-2 py-1.5 text-xs font-semibold text-white hover:bg-rose-700">Incorrect</button>
                    </div>
                    @if ($inspector['review'])
                        <p class="mt-2 text-[11px] text-slate-400">Last: <span class="font-semibold">{{ $inspector['review']->verdict }}</span> by {{ $inspector['review']->reviewer?->name ?? 'you' }} · {{ $inspector['review']->reviewed_at->diffForHumans() }}</p>
                    @endif
                </div>
            @endif
        </div>
    </div>
</div>
