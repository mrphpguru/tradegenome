<div class="mx-auto max-w-3xl px-4 py-6 sm:px-6 lg:px-8">
    @php
        $verdictStyle = [
            'valid'      => ['Entry conditions met',        'bg-green-50 text-green-700 ring-green-600/20 dark:bg-green-500/10 dark:text-green-300'],
            'invalid'    => ['Not yet',                     'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-gray-500/10 dark:text-gray-300'],
            'incomplete' => ['Can’t fully check — data pending', 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300'],
        ];
        $statusIcon = [
            'met'    => ['✓', 'text-green-600 dark:text-green-400'],
            'unmet'  => ['○', 'text-gray-400 dark:text-gray-500'],
            'nodata' => ['—', 'text-amber-500 dark:text-amber-400'],
        ];
        $freshStyle = [
            'live'  => ['🟢', 'Data live',    'bg-green-50 text-green-700 dark:bg-green-500/10 dark:text-green-300'],
            'stale' => ['🟡', 'Data stale',   'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300'],
            'none'  => ['⚪', 'No recent data', 'bg-gray-50 text-gray-500 dark:bg-gray-500/10 dark:text-gray-400'],
        ];
    @endphp

    <div class="mb-5">
        <h1 class="text-xl font-semibold text-gray-900 dark:text-gray-100">Strategy Check</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            Is <em>your</em> strategy valid right now? This evaluates your own entry rules against the latest
            facts and shows the evidence — it never tells you to buy or sell.
        </p>
    </div>

    @if ($strategies->isEmpty())
        <div class="rounded-lg border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
            No fact-based strategies yet. Build one in the <a href="{{ route('lab.home') }}" class="text-indigo-600 hover:underline dark:text-indigo-400">Strategy Lab</a>, then check it here.
        </div>
    @else
        {{-- Strategy picker + re-check --}}
        <div class="mb-5 flex flex-wrap items-center gap-3">
            <select wire:model.live="strategyId" class="rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">
                @foreach ($strategies as $s)
                    <option value="{{ $s->id }}">{{ $s->name }}</option>
                @endforeach
            </select>
            <button wire:click="$refresh" class="inline-flex items-center gap-1 rounded-md bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-500">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h5M20 20v-5h-5M20 9A8 8 0 0 0 6 6M4 15a8 8 0 0 0 14 3"/></svg>
                Re-check now
            </button>
        </div>

        @if ($evaluation)
            @php
                [$vLabel, $vClass] = $verdictStyle[$evaluation->verdict()];
                [$fIcon, $fLabel, $fClass] = $freshStyle[$freshness['state']];
            @endphp

            {{-- Freshness banner — first question for any live decision: can I trust this data? --}}
            <div class="mb-3 flex items-center justify-between rounded-lg px-4 py-2 text-sm font-medium {{ $fClass }}">
                <span>{{ $fIcon }} {{ $fLabel }}@if ($freshness['ago']) · last bar {{ $freshness['ago'] }} @endif</span>
                <span class="font-mono text-xs opacity-80">{{ $symbol ?: '—' }} · {{ $timeframe ?: '—' }}</span>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-200 dark:border-gray-700">
                {{-- Header: strategy + how many rules hold --}}
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 bg-gray-50 px-5 py-3 dark:border-gray-800 dark:bg-gray-800/50">
                    <div>
                        <span class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $strategy->name }}</span>
                        <span class="text-xs text-gray-500 dark:text-gray-400">· {{ $evaluation->direction }}</span>
                    </div>
                    <span class="inline-flex items-center rounded-md px-2.5 py-1 text-sm font-medium ring-1 ring-inset {{ $vClass }}">
                        {{ $vLabel }} · {{ $evaluation->met() }} of {{ $evaluation->total() }} rules
                    </span>
                </div>

                {{-- Conditions — the evidence, not a checkbox --}}
                <ul class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach ($evaluation->conditions as $c)
                        @php [$icon, $iconClass] = $statusIcon[$c->status]; @endphp
                        <li class="px-5 py-3">
                            <div class="flex items-start justify-between gap-3">
                                <div class="flex items-start gap-3">
                                    <span class="mt-0.5 text-lg font-bold leading-none {{ $iconClass }}">{{ $icon }}</span>
                                    <div>
                                        <div class="text-sm font-medium text-gray-800 dark:text-gray-200">{{ $c->label }}</div>
                                        @if ($c->detail)
                                            <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $c->detail }}</div>
                                        @endif
                                    </div>
                                </div>
                                <div class="flex flex-shrink-0 items-center gap-2">
                                    @if ($c->status === 'unmet' && $c->distance !== null && $c->distance > 0)
                                        <span class="rounded bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-700 dark:text-gray-300">
                                            {{ $c->distance >= 100 ? number_format($c->distance, 0) : number_format($c->distance, 2) }} to go
                                        </span>
                                    @endif
                                    <span class="rounded px-1.5 py-0.5 text-xs font-medium {{ $c->engine === 'option' ? 'bg-purple-50 text-purple-700 dark:bg-purple-500/10 dark:text-purple-300' : 'bg-blue-50 text-blue-700 dark:bg-blue-500/10 dark:text-blue-300' }}">
                                        {{ $c->engine === 'option' ? 'Option' : 'Price' }}
                                    </span>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>

                {{-- Footer: the logic + honest data caveats --}}
                <div class="border-t border-gray-100 bg-gray-50 px-5 py-2 text-xs text-gray-500 dark:border-gray-800 dark:bg-gray-800/50 dark:text-gray-400">
                    Rules combined with <span class="font-medium">{{ $evaluation->logic === 'any' ? 'ANY' : 'ALL' }}</span>. Checked as of {{ $evaluation->asOf }}.
                    @unless ($evaluation->priceHasData) <span class="text-amber-600 dark:text-amber-400">· No recent price structure — price conditions can’t be checked yet.</span> @endunless
                    @unless ($evaluation->optionHasData) <span class="text-amber-600 dark:text-amber-400">· No option facts for this scope yet.</span> @endunless
                </div>
            </div>
            <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">
                This is an evaluation of your own rules — evidence for your decision, not a recommendation.
            </p>
        @endif
    @endif
</div>
