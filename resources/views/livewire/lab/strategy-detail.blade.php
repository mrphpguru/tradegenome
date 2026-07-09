<div class="space-y-6">

    {{-- back --}}
    <a href="{{ route('lab.home') }}" wire:navigate
        class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-slate-700">
        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 010 1.06L9.06 10l3.73 3.71a.75.75 0 11-1.06 1.06l-4.25-4.24a.75.75 0 010-1.06l4.25-4.24a.75.75 0 011.06 0z" clip-rule="evenodd"/></svg>
        Strategy Lab
    </a>

    {{-- ============================================
         Hero
         ============================================ --}}
    <header class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2.5">
                    <h1 class="text-xl font-semibold text-slate-900">{{ $strategy->name }}</h1>
                    @if ($runnable)
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Runnable
                        </span>
                    @elseif (! $exprOk)
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-rose-50 px-2.5 py-0.5 text-xs font-medium text-rose-700">
                            <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>DSL gap
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-700">
                            <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>No data
                        </span>
                    @endif
                </div>

                <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-500">
                    <span class="font-mono text-xs text-slate-600">{{ $instrument ?: '—' }} · {{ $granularity }}</span>
                    <span class="text-slate-300">|</span>
                    <span>{{ $directionLabel }}</span>
                    <span class="text-slate-300">|</span>
                    <span>{{ $strategy->style?->label() ?? '—' }} · {{ ucfirst($strategy->status?->value ?? 'draft') }}</span>
                </div>

                <p class="mt-2 text-sm text-slate-500">
                    @if ($claim)
                        <span class="font-medium text-slate-700">Claim:</span> {{ $claim }}
                        <span class="ml-1 text-xs text-slate-400">— validated against data here</span>
                    @else
                        <span class="italic text-slate-400">No stated claim on this strategy.</span>
                    @endif
                    @if ($strategy->source_url)
                        · <a href="{{ $strategy->source_url }}" target="_blank" rel="noopener" class="text-primary-600 hover:text-primary-700">source ↗</a>
                    @endif
                </p>
            </div>

            <button type="button" disabled
                title="Forward deploy ships in step 4 (FT-1)"
                class="inline-flex cursor-not-allowed items-center gap-1.5 rounded-lg bg-primary-600/90 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3.105 2.289a.75.75 0 00-.826.95l1.414 4.926A1.5 1.5 0 005.135 9.25h6.115a.75.75 0 010 1.5H5.135a1.5 1.5 0 00-1.442 1.085l-1.414 4.926a.75.75 0 00.826.95 28.897 28.897 0 0015.293-7.155.75.75 0 000-1.114A28.897 28.897 0 003.105 2.289z"/></svg>
                Deploy
            </button>
        </div>
    </header>

    {{-- ============================================
         Tabs
         ============================================ --}}
    @php
        $tabs = [
            'definition' => 'Definition',
            'backtest'   => 'Backtest',
            'verdict'    => 'Thesis vs Reality',
            'forward'    => 'Forward Test',
            'compare'    => 'Compare',
        ];
    @endphp
    <div class="border-b border-slate-200">
        <nav class="-mb-px flex gap-6 overflow-x-auto">
            @foreach ($tabs as $key => $label)
                <button type="button" wire:click="setTab('{{ $key }}')"
                    @class([
                        'whitespace-nowrap border-b-2 px-1 py-2.5 text-sm font-medium transition',
                        'border-primary-600 text-primary-700' => $tab === $key,
                        'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-700' => $tab !== $key,
                    ])>
                    {{ $label }}
                    @if (in_array($key, ['compare'], true))
                        <span class="ml-1 rounded bg-slate-100 px-1 py-0.5 text-[10px] font-semibold uppercase text-slate-400">soon</span>
                    @endif
                </button>
            @endforeach
        </nav>
    </div>

    {{-- ============================================
         Panels
         ============================================ --}}
    @if ($tab === 'definition' && ! empty($strategy->metadata_json['structure']))
        {{-- Fact-based (Price Structure) strategy → the Structure Strategy Builder, family-routed. --}}
        @livewire('lab.structure-strategy-builder', ['strategy' => $strategy], key('ssb-'.$strategy->id))
    @elseif ($tab === 'definition')

        {{-- ── Validation lifecycle ───────────────────────────── --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Validation lifecycle</h2>
            <ol class="mt-4 flex items-center overflow-x-auto pb-1">
                @foreach ($lifecycle['stages'] as $i => $stage)
                    @php
                        $done = $i < $lifecycle['current'];
                        $isCurrent = $i === $lifecycle['current'];
                        $blockedHere = $isCurrent && $lifecycle['blocked'];
                    @endphp
                    <li class="flex shrink-0 items-center">
                        <div class="flex flex-col items-center gap-1.5">
                            <span @class([
                                'flex h-7 w-7 items-center justify-center rounded-full text-xs font-semibold',
                                'bg-emerald-500 text-white' => $done,
                                'bg-primary-600 text-white ring-4 ring-primary-100' => $isCurrent && ! $blockedHere,
                                'bg-amber-500 text-white ring-4 ring-amber-100' => $blockedHere,
                                'bg-slate-100 text-slate-400' => ! $done && ! $isCurrent,
                            ])>
                                @if ($done) ✓ @else {{ $i + 1 }} @endif
                            </span>
                            <span @class([
                                'whitespace-nowrap text-[11px] font-medium',
                                'text-slate-700' => $done || $isCurrent,
                                'text-slate-400' => ! $done && ! $isCurrent,
                            ])>{{ $stage }}</span>
                        </div>
                        @if (! $loop->last)
                            <span @class(['mx-2 mb-5 h-px w-10 sm:w-14', 'bg-emerald-400' => $done, 'bg-slate-200' => ! $done])></span>
                        @endif
                    </li>
                @endforeach
            </ol>
            @if ($lifecycle['blocked'])
                <p class="mt-3 inline-flex items-center gap-1.5 rounded-md bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700">
                    <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>Blocked here — {{ $lifecycle['blockReason'] }}
                </p>
            @else
                <p class="mt-3 text-xs text-slate-400">Backtested · Forward Testing · Validated activate as those steps record real runs (steps 3–4).</p>
            @endif
        </section>

        {{-- ── Next action + Claim/Hypothesis ──────────────────── --}}
        <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
            {{-- Next action --}}
            <section class="flex flex-col rounded-2xl border border-primary-200 bg-white p-5 shadow-sm ring-1 ring-primary-50">
                <h2 class="text-[11px] font-semibold uppercase tracking-wide text-primary-500">Next action</h2>
                <p class="mt-1.5 text-base font-semibold text-slate-900">{{ $nextAction['title'] }}</p>
                <p class="mt-1 text-sm text-slate-500">{{ $nextAction['body'] }}</p>
                @if ($nextAction['hint'])
                    <code class="mt-3 block overflow-x-auto rounded-lg bg-slate-900 px-3 py-2 font-mono text-xs text-slate-100">{{ $nextAction['hint'] }}</code>
                @endif
                <div class="mt-4">
                    @if ($nextAction['enabled'] && $nextAction['tab'])
                        <button type="button" wire:click="setTab('{{ $nextAction['tab'] }}')"
                            class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700">
                            {{ $nextAction['cta'] }}
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 010-1.06L10.94 10 7.21 6.29a.75.75 0 111.06-1.06l4.25 4.24a.75.75 0 010 1.06l-4.25 4.24a.75.75 0 01-1.06 0z" clip-rule="evenodd"/></svg>
                        </button>
                    @else
                        <span class="inline-flex cursor-not-allowed items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-4 py-2 text-sm font-medium text-slate-400">{{ $nextAction['cta'] }} · soon</span>
                    @endif
                </div>
            </section>

            {{-- Claim / Hypothesis --}}
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Claim / Hypothesis</h2>
                <p class="mt-1.5 text-[11px] font-semibold uppercase tracking-wide text-slate-400">What is being validated</p>
                <p class="mt-1 text-sm text-slate-800">
                    @if ($claim)
                        Whether the strategy delivers <span class="font-medium text-slate-900">{{ $claim }}</span>.
                    @else
                        Whether this strategy has a tradeable edge once realistic costs are applied.
                    @endif
                </p>
                <p class="mt-3 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Validation status</p>
                <span @class([
                    'mt-1 inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium',
                    'bg-emerald-50 text-emerald-700' => $runnable,
                    'bg-amber-50 text-amber-700' => ! $runnable,
                ])>
                    <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $runnable, 'bg-amber-500' => ! $runnable])></span>
                    {{ $validationStatus }}
                </span>
            </section>
        </div>

        {{-- ── Strategy thesis ─────────────────────────────────── --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Strategy thesis</h2>
            @if ($thesis['summary'])
                <p class="mt-1.5 text-sm leading-relaxed text-slate-800">{{ $thesis['summary'] }}</p>
            @else
                <p class="mt-1.5 text-sm italic text-slate-400">No thesis described for this strategy.</p>
            @endif
            <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div class="rounded-xl border border-emerald-100 bg-emerald-50/50 p-3">
                    <div class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wide text-emerald-700">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0l-3.5-3.5a1 1 0 011.4-1.4l2.8 2.79 6.8-6.79a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                        Best environment
                    </div>
                    <p class="mt-1 text-sm text-slate-700">{{ $thesis['best'] ?? '—' }}</p>
                </div>
                <div class="rounded-xl border border-rose-100 bg-rose-50/50 p-3">
                    <div class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wide text-rose-700">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.7 7.3a1 1 0 00-1.4 1.4L8.59 10l-1.3 1.3a1 1 0 101.42 1.4L10 11.42l1.3 1.3a1 1 0 001.4-1.42L11.42 10l1.3-1.3a1 1 0 10-1.42-1.4L10 8.59l-1.3-1.3z" clip-rule="evenodd"/></svg>
                        Worst environment
                    </div>
                    <p class="mt-1 text-sm text-slate-700">{{ $thesis['worst'] ?? '—' }}</p>
                </div>
            </div>
        </section>

        {{-- ── Definition (kept) ───────────────────────────────── --}}
        <div class="grid grid-cols-1 gap-5 lg:grid-cols-[1fr_320px]">

            {{-- Definition --}}
            <section class="space-y-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div>
                    <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Direction</h2>
                    <p class="mt-1 text-sm text-slate-800">{{ $directionLabel }}</p>
                </div>

                @if (count($isProcess ? $processIndicators : $narration->indicators))
                    <div>
                        <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Indicators</h2>
                        <ul class="mt-1.5 space-y-1">
                            @foreach ($isProcess ? $processIndicators : $narration->indicators as $line)
                                <li class="flex items-center gap-2 font-mono text-sm text-slate-700">
                                    <span class="h-1 w-1 rounded-full bg-slate-300"></span>{{ $line }}
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($isProcess)
                    {{-- Sequence (state-machine strategy) --}}
                    <div>
                        <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">The sequence <span class="text-slate-400">· top → bottom = in order</span></h2>
                        <ol class="mt-2 space-y-2">
                            @foreach ($sequence as $i => $row)
                                <li class="flex items-start gap-3">
                                    <span class="mt-0.5 inline-flex h-5 min-w-[1.25rem] items-center justify-center rounded-full bg-slate-100 px-1 text-[11px] font-semibold text-slate-500">{{ $i + 1 }}</span>
                                    <div class="min-w-0">
                                        <span class="text-[10px] font-semibold uppercase tracking-wide text-slate-400">{{ $row['label'] }}</span>
                                        <p class="font-mono text-sm text-slate-800">{{ $row['text'] }}</p>
                                        @if (! empty($row['note']))
                                            <p class="mt-0.5 text-xs italic text-slate-500">{{ $row['note'] }}</p>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @else
                    <div>
                        <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                            Entry · <span class="text-slate-500">{{ $narration->entryMode }} of</span>
                        </h2>
                        <ul class="mt-1.5 space-y-1">
                            @forelse ($narration->entryLines as $line)
                                <li class="flex items-start gap-2 text-sm text-slate-800">
                                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-emerald-400"></span>
                                    <span class="font-mono">{{ $line }}</span>
                                </li>
                            @empty
                                <li class="text-sm text-slate-400">No entry conditions defined.</li>
                            @endforelse
                        </ul>
                    </div>

                    <div>
                        <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Exit</h2>
                        <ul class="mt-1.5 space-y-1">
                            @foreach ($narration->exitLines as $line)
                                <li class="flex items-start gap-2 text-sm text-slate-800">
                                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-rose-300"></span>
                                    <span class="font-mono">{{ $line }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>

            {{-- Side: coverage + expressibility --}}
            <aside class="space-y-4">
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Data coverage</h2>
                    @if ($coverage)
                        <div class="mt-2 flex items-center gap-1.5 text-sm font-medium text-emerald-700">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>{{ number_format($coverage['completeness'], 0) }}% complete
                        </div>
                        <p class="mt-1 font-mono text-xs text-slate-500">{{ number_format($coverage['points']) }} bars</p>
                        <p class="mt-0.5 font-mono text-xs text-slate-400">{{ $coverage['start'] }} → {{ $coverage['end'] }}</p>
                    @else
                        <div class="mt-2 flex items-center gap-1.5 text-sm font-medium text-amber-700">
                            <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>No data
                        </div>
                        <p class="mt-1 text-xs text-slate-400">No candles ingested for {{ $instrument ?: 'this scope' }} · {{ $granularity }}.</p>
                    @endif
                </div>

                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <h2 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Expressibility</h2>
                    @if ($exprOk)
                        <div class="mt-2 flex items-center gap-1.5 text-sm font-medium text-emerald-700">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>All rules supported
                        </div>
                        <p class="mt-1 text-xs text-slate-400">Every indicator, operator and reference exists in the engine.</p>
                    @else
                        <div class="mt-2 flex items-center gap-1.5 text-sm font-medium text-rose-700">
                            <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>DSL gap
                        </div>
                        <p class="mt-1 text-xs text-slate-500">{{ $expressibility->reason }}</p>
                    @endif
                </div>
            </aside>
        </div>
    @elseif ($tab === 'backtest')
        @if (! empty($strategy->metadata_json['structure']))
            @livewire('lab.structure-backtest-panel', ['strategy' => $strategy], key('sbt-'.$strategy->id))
        @else
            @livewire('lab.backtest-workspace', ['strategy' => $strategy], key('backtest-'.$strategy->id))
        @endif
    @elseif ($tab === 'verdict')
        @livewire('lab.verdict-panel', ['strategy' => $strategy], key('verdict-'.$strategy->id))
    @elseif ($tab === 'forward')
        @if (! empty($strategy->metadata_json['structure']))
            @livewire('lab.structure-forward-panel', ['strategy' => $strategy], key('sfwd-'.$strategy->id))
        @else
            @livewire('lab.forward-test-panel', ['strategy' => $strategy], key('forward-'.$strategy->id))
        @endif
    @else
        {{-- Placeholder panel (Compare) --}}
        <section class="rounded-2xl border border-dashed border-slate-200 bg-white px-5 py-16 text-center shadow-sm">
            <div class="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-slate-100 text-slate-400">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="h-5 w-5">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l2.5 2.5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/>
                </svg>
            </div>
            <p class="mt-3 text-sm font-medium text-slate-600">{{ $tabs[$tab] }} — coming soon</p>
            <p class="mt-1 text-xs text-slate-400">
                @switch($tab)
                    @case('forward') Forward testing ships in step 4 (FT-1). @break
                    @case('compare') Strategy comparison ships in step 5. @break
                @endswitch
            </p>
        </section>
    @endif
</div>
