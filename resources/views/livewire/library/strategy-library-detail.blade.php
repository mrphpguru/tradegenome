<div class="space-y-4">

    @php
        $tier = $entry->tier->value;
        $badge = [
            'deployable'   => ['bg-emerald-50 text-emerald-700 ring-emerald-600/20', 'Deployable'],
            'reference'    => ['bg-amber-50 text-amber-700 ring-amber-600/20', 'Reference'],
            'encyclopedia' => ['bg-slate-100 text-slate-600 ring-slate-500/20', 'Encyclopedia'],
        ][$tier];
        $levelColor = ['entry' => '#0ea5e9', 'stop' => '#f43f5e', 'target' => '#10b981', 'reference' => '#94a3b8'];
        $tfLabels = ['m1' => '1-minute', 'm3' => '3-minute', 'm5' => '5-minute', 'm15' => '15-minute', 'm30' => '30-minute', 'h1' => '1-hour', 'h4' => '4-hour', 'd1' => 'Daily'];
        $tfLabel = $tfLabels[$timeframe] ?? strtoupper($timeframe);
        $hasOverview = ! empty($profile->overview['best_conditions']) || ! empty($profile->overview['worst_conditions']) || ! empty($profile->overview['market_logic']);
    @endphp

    {{-- Back link --}}
    <a href="{{ route('library.home') }}" wire:navigate class="inline-flex items-center gap-1 text-xs font-medium text-slate-500 hover:text-slate-700">
        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 0 1 0 1.06L9.06 10l3.73 3.71a.75.75 0 1 1-1.06 1.06l-4.25-4.24a.75.75 0 0 1 0-1.06l4.25-4.24a.75.75 0 0 1 1.06 0z" clip-rule="evenodd"/></svg>
        Strategy Library
    </a>

    {{-- Hero — with the Clone action beside it --}}
    <header class="rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <div class="flex items-center gap-2">
                    <h1 class="text-xl font-semibold text-slate-900">{{ $strategy->name }}</h1>
                    <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide ring-1 ring-inset {{ $badge[0] }}">{{ $badge[1] }}</span>
                    @if ($entry->verified)
                        <span class="inline-flex items-center gap-1 rounded-full bg-sky-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-sky-700 ring-1 ring-inset ring-sky-600/20">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-7 7a1 1 0 0 1-1.4 0l-3.5-3.5a1 1 0 1 1 1.4-1.4l2.8 2.79 6.3-6.29a1 1 0 0 1 1.4 0z" clip-rule="evenodd"/></svg>
                            Verified
                        </span>
                    @endif
                </div>
                <p class="mt-1 text-[11px] font-medium uppercase tracking-wide text-slate-400">
                    {{ $profile->category }} · {{ $profile->family->label() }} · {{ ucfirst($profile->difficulty) }} · {{ $instrument }} {{ $timeframe }}
                </p>
                <p class="mt-2 max-w-3xl text-sm text-slate-600">{{ $profile->summary() }}</p>
            </div>

            {{-- Clone action, beside the hero --}}
            <div class="shrink-0 text-right">
                @if ($entry->cloneable)
                    <button type="button" wire:click="cloneStrategy" wire:loading.attr="disabled" wire:target="cloneStrategy"
                        class="inline-flex items-center gap-1.5 rounded-md bg-primary-600 px-3 py-2 text-xs font-semibold text-white hover:bg-primary-700 disabled:opacity-60">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M7 3a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2H7z"/><path d="M3 7a2 2 0 0 1 1-1.732V15a2 2 0 0 0 2 2h7.732A2 2 0 0 1 12 18H6a3 3 0 0 1-3-3V7z"/></svg>
                        <span wire:loading.remove wire:target="cloneStrategy">Clone into Strategy Lab</span>
                        <span wire:loading wire:target="cloneStrategy">Cloning…</span>
                    </button>
                    @if ($tier === 'reference')
                        <p class="mt-1 text-[11px] text-amber-600">Runnable — data not ingested yet.</p>
                    @else
                        <p class="mt-1 text-[11px] text-slate-400">Opens an editable copy.</p>
                    @endif
                @else
                    <span class="inline-block rounded-md bg-slate-100 px-3 py-2 text-xs font-medium text-slate-500">Not yet runnable in Lab</span>
                @endif

                @if ($canManageLearning)
                    <a href="{{ route('library.manage', $strategy->id) }}" wire:navigate
                       class="mt-2 inline-flex items-center gap-1 text-[11px] font-medium text-slate-400 hover:text-primary-600">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path d="M17.414 2.586a2 2 0 0 0-2.828 0L7 10.172V13h2.828l7.586-7.586a2 2 0 0 0 0-2.828z"/><path fill-rule="evenodd" d="M2 6a2 2 0 0 1 2-2h5a1 1 0 0 1 0 2H4v10h10v-5a1 1 0 1 1 2 0v5a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6z" clip-rule="evenodd"/></svg>
                        Manage learning assets
                    </a>
                @endif
            </div>
        </div>
    </header>

    {{-- ============ Body: content column (Overview → setup diagram → …) + meta sidebar (Method → …) ============ --}}
    {{-- Overview and the setup diagram share the left column so the diagram sits directly beneath --}}
    {{-- Overview with no gap; Method leads the right column beside Overview. --}}
    <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">

        <div class="space-y-4 lg:col-span-2">

            {{-- Overview --}}
            @if ($hasOverview)
                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 class="text-sm font-semibold text-slate-900">Overview</h2>
                    <dl class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        @if (!empty($profile->overview['best_conditions']))
                            <div><dt class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600">Best conditions</dt><dd class="mt-0.5 text-sm text-slate-600">{{ $profile->overview['best_conditions'] }}</dd></div>
                        @endif
                        @if (!empty($profile->overview['worst_conditions']))
                            <div><dt class="text-[11px] font-semibold uppercase tracking-wide text-amber-600">Worst conditions</dt><dd class="mt-0.5 text-sm text-slate-600">{{ $profile->overview['worst_conditions'] }}</dd></div>
                        @endif
                        @if (!empty($profile->overview['market_logic']))
                            <div class="sm:col-span-2"><dt class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Market logic</dt><dd class="mt-0.5 text-sm text-slate-600">{{ $profile->overview['market_logic'] }}</dd></div>
                        @endif
                    </dl>
                </section>
            @endif

            {{-- Learn this strategy — uploaded educational media leads (admin-authored), when present --}}
            @if ($learningBySection->isNotEmpty())
                @include('livewire.library.partials.learn')
            @endif

            {{-- The setup at a glance — full width of the content column, directly under Overview --}}
            @if ($diagram)
                @include('livewire.library.partials.setup-diagram')
            @endif

            {{-- Risk & Management --}}
            @if ($profile->hasRisk())
                @include('livewire.library.partials.risk')
            @endif

            {{-- How TradeGenome runs this (optional — runnable strategies only) --}}
            @if ($engine['kind'] !== 'none')
                <section class="rounded-2xl border border-slate-200 bg-slate-50 p-5 shadow-sm">
                    <div class="flex items-center gap-2">
                        <h2 class="text-sm font-semibold text-slate-900">How TradeGenome runs this</h2>
                        <span class="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] font-medium text-slate-600">engine rules</span>
                    </div>
                    @if ($engine['indicators'])
                        <p class="mt-2 font-mono text-xs text-slate-500">{{ implode('   ·   ', $engine['indicators']) }}</p>
                    @endif

                    @if ($engine['kind'] === 'process')
                        <ol class="mt-3 space-y-2">
                            @foreach ($engine['sequence'] as $step)
                                <li class="rounded-lg border border-slate-200 bg-white p-3">
                                    <div class="flex items-baseline gap-2">
                                        <span class="text-[11px] font-semibold uppercase tracking-wide text-primary-600">{{ $step['label'] }}</span>
                                        <code class="text-xs text-slate-500">{{ $step['text'] }}</code>
                                    </div>
                                    @if (!empty($step['note']))
                                        <p class="mt-1 text-sm text-slate-600">{{ $step['note'] }}</p>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    @else
                        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Entry ({{ $engine['entryMode'] }})</h3>
                                <ul class="mt-1 space-y-1 text-sm text-slate-600">
                                    @foreach ($engine['entryLines'] as $line)
                                        <li class="flex gap-2"><span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-emerald-400"></span>{{ $line }}</li>
                                    @endforeach
                                </ul>
                            </div>
                            <div>
                                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Exit</h3>
                                <ul class="mt-1 space-y-1 text-sm text-slate-600">
                                    @foreach ($engine['exitLines'] as $line)
                                        <li class="flex gap-2"><span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-amber-400"></span>{{ $line }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    @endif
                </section>
            @endif

            {{-- What to expect --}}
            @if ($profile->hasExpectation())
                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 class="text-sm font-semibold text-slate-900">What to expect</h2>
                    <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        @if ($profile->whenItShines())
                            <div><dt class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600">When it shines</dt><dd class="mt-0.5 text-sm text-slate-600">{{ $profile->whenItShines() }}</dd></div>
                        @endif
                        @if ($profile->whenItFails())
                            <div><dt class="text-[11px] font-semibold uppercase tracking-wide text-amber-600">When it fails</dt><dd class="mt-0.5 text-sm text-slate-600">{{ $profile->whenItFails() }}</dd></div>
                        @endif
                        @if ($profile->commonMistakes())
                            <div class="sm:col-span-2">
                                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Common mistakes</h3>
                                <ul class="mt-1 space-y-1 text-sm text-slate-600">
                                    @foreach ($profile->commonMistakes() as $item)
                                        <li class="flex gap-2"><span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-rose-300"></span>{{ $item }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                </section>
            @endif
        </div>

        {{-- SIDEBAR — Method (beside Overview) + meta --}}
        <aside class="space-y-4 self-start lg:sticky lg:top-4">

            {{-- Method --}}
            @if ($profile->hasMethod())
                @include('livewire.library.partials.method', ['dense' => true])
            @endif

            {{-- Reference backtest (evidence — computed, provenance-first; ADR-004/005) --}}
            @if ($entry->reference)
                @php $ref = $entry->reference; @endphp
                <div class="rounded-2xl border border-sky-200 bg-sky-50/40 p-4 shadow-sm">
                    <div class="flex items-center gap-2">
                        <h2 class="text-sm font-semibold text-slate-900">Reference backtest</h2>
                        @if ($entry->verified)
                            <span class="rounded bg-sky-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-sky-700">Verified</span>
                        @endif
                    </div>
                    <p class="mt-1 text-[11px] text-slate-500">
                        {{ $instrument }} · {{ $ref->granularity }} · {{ number_format($ref->candles_count) }} candles ·
                        {{ $ref->window_from->toDateString() }} → {{ $ref->window_to->toDateString() }}
                    </p>
                    @if ($entry->verified)
                        <dl class="mt-3 space-y-1.5">
                            @php
                                $rows = [
                                    ['Trades', number_format($ref->trades)],
                                    ['Win rate', $ref->metric('win_rate') !== null ? number_format($ref->metric('win_rate') * 100, 1).'%' : '—'],
                                    ['Profit factor', $ref->metric('profit_factor') !== null ? number_format($ref->metric('profit_factor'), 2) : '—'],
                                    ['Max drawdown', $ref->metric('max_drawdown_pct') !== null ? number_format($ref->metric('max_drawdown_pct'), 1).'%' : '—'],
                                    ['Net return', $ref->metric('net_return_pct') !== null ? number_format($ref->metric('net_return_pct'), 2).'%' : '—'],
                                ];
                            @endphp
                            @foreach ($rows as [$label, $value])
                                <div class="flex items-baseline justify-between">
                                    <dt class="text-xs text-slate-500">{{ $label }}</dt>
                                    <dd class="font-mono text-sm font-semibold tabular-nums text-slate-900">{{ $value }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    @else
                        <p class="mt-2 text-xs text-slate-500">Not enough trades in the reference window (n={{ $ref->trades }}, need {{ config('library.verification_min_trades') }}).</p>
                    @endif
                </div>
            @endif

            {{-- Quick facts --}}
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <h2 class="text-sm font-semibold text-slate-900">Quick facts</h2>
                <dl class="mt-3 space-y-2 text-sm">
                    @php
                        $facts = array_filter([
                            'Category' => $profile->category,
                            'Family' => $profile->family->label(),
                            'Difficulty' => ucfirst($profile->difficulty),
                            'Instrument' => trim($instrument.' '.$timeframe),
                            'Timeframe' => $tfLabel,
                            'Markets' => $profile->markets() ? implode(', ', $profile->markets()) : null,
                            'Works in' => $profile->worksRegimes() ? implode(', ', array_map(fn ($r) => str_replace('_', ' ', $r), $profile->worksRegimes())) : null,
                        ]);
                    @endphp
                    @foreach ($facts as $label => $value)
                        <div class="flex items-baseline justify-between gap-3">
                            <dt class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $label }}</dt>
                            <dd class="text-right text-slate-600">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
            </div>

            {{-- Related strategies (clickable when the related strategy is in the library) --}}
            @if ($profile->similar() || $profile->opposite())
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <h2 class="text-sm font-semibold text-slate-900">Related strategies</h2>
                    <div class="mt-2 space-y-2 text-sm text-slate-600">
                        @foreach (['Similar' => $profile->similar(), 'Opposite' => $profile->opposite()] as $label => $names)
                            @if ($names)
                                <p>
                                    <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $label }}:</span>
                                    @foreach ($names as $name)
                                        @if (isset($relatedIds[$name]))<a href="{{ route('library.strategy', $relatedIds[$name]) }}" wire:navigate class="font-medium text-primary-600 hover:text-primary-700 hover:underline">{{ $name }}</a>@else<span>{{ $name }}</span>@endif@unless ($loop->last), @endunless
                                    @endforeach
                                </p>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Tags --}}
            @if (!empty($profile->tags))
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($profile->tags as $tag)
                        <span class="rounded bg-slate-100 px-2 py-0.5 text-xs text-slate-500">#{{ $tag }}</span>
                    @endforeach
                </div>
            @endif
        </aside>
    </div>

    {{-- Descriptive-only notice (A→B; reference backtests arrive in P4) --}}
    <p class="text-xs text-slate-400">
        Performance figures are shown only once TradeGenome runs a reference backtest on its own warehouse. None are authored here.
    </p>
</div>
