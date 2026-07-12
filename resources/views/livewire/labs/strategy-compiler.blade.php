<div class="mx-auto max-w-4xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">

    {{-- ── Header ──────────────────────────────────────────────────────── --}}
    <header>
        <div class="flex items-center gap-3">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Strategy Compiler</h1>
            <span class="inline-flex items-center rounded-full bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-amber-700 ring-1 ring-inset ring-amber-600/20">Labs</span>
        </div>
        <p class="mt-1 text-sm text-slate-500">Type a strategy and watch the compiler turn it into structured artifacts. Deterministic · no AI · nothing is saved.</p>
    </header>

    {{-- ── Strategy input ──────────────────────────────────────────────── --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <label for="strategy-input" class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Strategy</label>
        <input id="strategy-input" type="text" wire:model="input" wire:keydown.enter="compile"
               class="mt-2 block w-full rounded-xl border-slate-200 bg-slate-50 px-4 py-2.5 font-mono text-sm text-slate-900 focus:border-primary-500 focus:bg-white focus:ring-2 focus:ring-primary-500/30"
               placeholder="Buy when Close > EMA(5)">
        <div class="mt-3 flex items-center gap-2">
            <button type="button" wire:click="compile"
                    class="inline-flex items-center gap-1.5 rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700">
                Compile
            </button>
            <button type="button" disabled title="Coming soon"
                    class="inline-flex cursor-not-allowed items-center gap-1.5 rounded-xl border border-slate-200 bg-slate-50 px-4 py-2 text-sm font-semibold text-slate-400">
                Open in Builder
                <span class="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] font-medium uppercase text-slate-500">Coming soon</span>
            </button>
            <span class="ml-auto text-xs text-slate-400">MVP-001 supports one strategy: <code class="text-slate-500">Buy when Close &gt; EMA(5)</code></span>
        </div>
    </section>

    @if ($error)
        <div class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">
            {{ $error }}
        </div>
    @endif

    @if ($compilation)
        {{-- ── Builder Projection (trader-first) ───────────────────────── --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Builder Projection</h2>
            <div class="mt-4">
                @include('livewire.labs.partials.builder-block', ['block' => $compilation->builderProjection()])
            </div>
        </section>

        {{-- ── Canonical Projection ────────────────────────────────────── --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Canonical Projection</h2>
            <p class="mt-1 text-xs text-slate-400">Execution-shaped payload with resolved symbol ids · derived directly (no Version).</p>
            <pre class="mt-3 overflow-x-auto rounded-lg bg-slate-900 p-4 text-[11px] leading-relaxed text-slate-100">{{ json_encode($compilation->canonicalProjection(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        </section>

        {{-- ── Explain Projection ──────────────────────────────────────── --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Explain Projection</h2>
            <p class="mt-1 text-xs text-slate-400">How the strategy traces from source → AST → symbols → canonical. Facts only.</p>
            <ol class="mt-3 space-y-1.5">
                @foreach ($compilation->explainProjection() as $i => $fragment)
                    <li class="flex gap-3 text-sm text-slate-600">
                        <span class="flex h-5 w-5 flex-none items-center justify-center rounded-full bg-slate-100 text-[11px] font-semibold text-slate-500">{{ $i + 1 }}</span>
                        <span>{{ $fragment }}</span>
                    </li>
                @endforeach
            </ol>
        </section>

        {{-- ── Compilation Report ──────────────────────────────────────── --}}
        @if ($compilation->report())
            @php $report = $compilation->report(); @endphp
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center gap-3">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Compilation Report</h2>
                    @if ($report->fullyResolved())
                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-600/20">✓ Fully resolved</span>
                    @else
                        <span class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-700 ring-1 ring-inset ring-amber-600/20">⚠ {{ $report->diagnosticCount() }} diagnostic(s)</span>
                    @endif
                </div>
                <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 text-sm sm:grid-cols-3">
                    <div><dt class="text-xs uppercase tracking-wide text-slate-400">References</dt><dd class="mt-0.5 font-semibold text-slate-900">{{ $report->referenceCount() }}</dd></div>
                    <div><dt class="text-xs uppercase tracking-wide text-slate-400">Symbols</dt><dd class="mt-0.5 font-semibold text-slate-900">{{ $report->symbolCount() }}</dd></div>
                    <div><dt class="text-xs uppercase tracking-wide text-slate-400">Diagnostics</dt><dd class="mt-0.5 font-semibold text-slate-900">{{ $report->diagnosticCount() }}</dd></div>
                    <div class="col-span-2 min-w-0 sm:col-span-3"><dt class="text-xs uppercase tracking-wide text-slate-400">AST id</dt><dd class="mt-0.5 truncate font-mono text-xs text-slate-600">{{ $report->astId() }}</dd></div>
                    <div class="col-span-2 min-w-0 sm:col-span-3"><dt class="text-xs uppercase tracking-wide text-slate-400">Canonical hash</dt><dd class="mt-0.5 truncate font-mono text-xs text-slate-600">{{ $report->canonicalHash() }}</dd></div>
                </dl>
                <p class="mt-3 text-xs text-slate-400">Deterministic — the same strategy always produces this exact report.</p>
            </section>
        @endif

        {{-- ── Engineer detail (collapsible) ───────────────────────────── --}}
        <section x-data="{ open: false }" class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <button type="button" x-on:click="open = !open" class="flex w-full items-center justify-between px-5 py-4 text-left">
                <span class="text-sm font-semibold uppercase tracking-wide text-slate-500">AST</span>
                <span class="text-xs text-slate-400" x-text="open ? 'Hide' : 'Show'">Show</span>
            </button>
            <div x-show="open" x-cloak class="border-t border-slate-100 px-5 py-4">
                <pre class="overflow-x-auto rounded-lg bg-slate-900 p-4 text-[11px] leading-relaxed text-slate-100">{{ json_encode($compilation->ast()->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
            </div>
        </section>

        <section x-data="{ open: false }" class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <button type="button" x-on:click="open = !open" class="flex w-full items-center justify-between px-5 py-4 text-left">
                <span class="text-sm font-semibold uppercase tracking-wide text-slate-500">Resolved Symbols</span>
                <span class="text-xs" :class="{{ json_encode($compilation->resolution()->isFullyResolved()) }} ? 'text-emerald-600' : 'text-amber-600'" x-text="open ? 'Hide' : '{{ $compilation->resolution()->isFullyResolved() ? 'All resolved' : 'Has diagnostics' }}'"></span>
            </button>
            <div x-show="open" x-cloak class="border-t border-slate-100 px-5 py-4">
                <ul class="divide-y divide-slate-100">
                    @foreach ($compilation->resolution()->symbolTable()->all() as $symbol)
                        <li class="flex items-center gap-3 py-2 text-sm">
                            <span class="inline-flex w-24 justify-center rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-slate-600">{{ $symbol->category() }}</span>
                            <span class="font-mono font-medium text-slate-900">{{ $symbol->name() }}</span>
                            <span class="ml-auto font-mono text-[11px] text-slate-400">{{ $symbol->symbolId() }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif
</div>
