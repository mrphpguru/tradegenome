<x-app-layout>
    <div class="mx-auto max-w-4xl space-y-6">

        {{-- back --}}
        <a href="{{ route('lab.home') }}" wire:navigate class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-slate-700">
            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 010 1.06L9.06 10l3.73 3.71a.75.75 0 11-1.06 1.06l-4.25-4.24a.75.75 0 010-1.06l4.25-4.24a.75.75 0 011.06 0z" clip-rule="evenodd"/></svg>
            Strategy Lab
        </a>

        <header>
            <h1 class="text-xl font-semibold text-slate-900">New strategy — pick your pace</h1>
            <p class="mt-1 text-sm text-slate-500">
                Same engine, same validation (Thesis → Backtest → Verdict → Ledger). The only difference is how much
                you set up now: get the idea down fast, or walk the full pre-registration before you lock.
            </p>
        </header>

        {{-- ── House Playbook (featured source) ───────────────────── --}}
        <a href="{{ route('lab.playbook') }}" wire:navigate
            class="group flex flex-col rounded-2xl border border-primary-200 bg-gradient-to-br from-primary-50 to-white p-6 shadow-sm transition hover:border-primary-400 hover:shadow-md sm:flex-row sm:items-center sm:gap-6">
            <div class="flex-1">
                <div class="flex items-center gap-2">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-primary-600 px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-white">New</span>
                    <h2 class="text-lg font-semibold text-slate-900">Start from a House Playbook</h2>
                </div>
                <p class="mt-1.5 text-sm text-slate-600">A proven price-structure pattern (Order Block Retest, BOS + FVG Momentum, CHoCH Reversal…) built entirely from market facts. We pre-fill the conditions and risk — you edit, backtest, forward-test and deploy the usual way.</p>
                <p class="mt-2 text-[11px] font-medium text-primary-700">Zero candle scanning — entries are queries over stored Price Structure facts.</p>
            </div>
            <span class="mt-4 inline-flex shrink-0 items-center gap-1.5 rounded-md bg-primary-600 px-4 py-2 text-sm font-semibold text-white group-hover:bg-primary-700 sm:mt-0">
                Browse playbooks
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 transition group-hover:translate-x-0.5"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L10.94 10 7.23 6.29a.75.75 0 111.04-1.08l4.25 4.25a.75.75 0 010 1.08l-4.25 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
            </span>
        </a>

        <div class="relative py-1 text-center">
            <span class="bg-slate-50 px-3 text-[11px] font-medium uppercase tracking-wide text-slate-400">or build your own</span>
        </div>

        <div class="grid grid-cols-1 gap-5 md:grid-cols-2">

            {{-- ── Quick build (shorter) ───────────────────────────── --}}
            <a href="{{ route('lab.build') }}" wire:navigate
                class="group flex flex-col rounded-2xl border border-slate-200 bg-white p-6 shadow-sm transition hover:border-primary-300 hover:shadow-md">
                <div class="flex items-center justify-between">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-primary-50 px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-primary-700">Shorter</span>
                    <span class="text-[11px] font-medium text-slate-400">~2 min</span>
                </div>
                <h2 class="mt-3 text-lg font-semibold text-slate-900">Quick build</h2>
                <p class="mt-1 text-sm text-slate-500">Compose the setup as ordered steps and save in minutes. A light thesis is captured so it still gets a verdict — enrich it later.</p>

                <p class="mt-4 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Use this when</p>
                <ul class="mt-1.5 space-y-1 text-sm text-slate-600">
                    <li class="flex gap-2"><span class="text-primary-500">•</span> You already know the setup and want it down fast.</li>
                    <li class="flex gap-2"><span class="text-primary-500">•</span> It’s a multi-step / discretionary entry (e.g. wait for extension → mark a rejection candle → enter on the break).</li>
                    <li class="flex gap-2"><span class="text-primary-500">•</span> You’ll flesh out the full hypothesis afterwards.</li>
                </ul>

                <p class="mt-4 text-[11px] font-semibold uppercase tracking-wide text-slate-400">You get</p>
                <p class="mt-1.5 text-xs text-slate-500">Wait · Mark · Enter sequence, named candle anchors, invalidation &amp; timeout, the candle-pattern Glossary, operand pickers, and a live plain-English read-out.</p>

                <span class="mt-5 inline-flex items-center gap-1.5 text-sm font-semibold text-primary-600 group-hover:text-primary-700">
                    Start quick build
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 transition group-hover:translate-x-0.5"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L10.94 10 7.23 6.29a.75.75 0 111.04-1.08l4.25 4.25a.75.75 0 010 1.08l-4.25 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                </span>
            </a>

            {{-- ── Guided setup (longer) ───────────────────────────── --}}
            <a href="{{ route('lab.wizard') }}" wire:navigate
                class="group flex flex-col rounded-2xl border border-slate-200 bg-white p-6 shadow-sm transition hover:border-violet-300 hover:shadow-md">
                <div class="flex items-center justify-between">
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-violet-50 px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-violet-700">Longer</span>
                    <span class="text-[11px] font-medium text-slate-400">9 steps</span>
                </div>
                <h2 class="mt-3 text-lg font-semibold text-slate-900">Guided setup</h2>
                <p class="mt-1 text-sm text-slate-500">A step-by-step walkthrough that pre-registers your full hypothesis — intent, claim, thesis, risk and failure criteria — before you lock.</p>

                <p class="mt-4 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Use this when</p>
                <ul class="mt-1.5 space-y-1 text-sm text-slate-600">
                    <li class="flex gap-2"><span class="text-violet-500">•</span> You want the full pre-registration ritual before committing.</li>
                    <li class="flex gap-2"><span class="text-violet-500">•</span> You’re newer and want the steps to prompt you through the thinking.</li>
                    <li class="flex gap-2"><span class="text-violet-500">•</span> The edge is a single-trigger / systematic rule.</li>
                </ul>

                <p class="mt-4 text-[11px] font-semibold uppercase tracking-wide text-slate-400">The walkthrough</p>
                <p class="mt-1.5 font-mono text-[11px] leading-relaxed text-slate-500">Intent → Claim → Market → Thesis → Risk &amp; Capital → Rules → Position → Fingerprint → Lock</p>

                <span class="mt-5 inline-flex items-center gap-1.5 text-sm font-semibold text-violet-600 group-hover:text-violet-700">
                    Start guided setup
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 transition group-hover:translate-x-0.5"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L10.94 10 7.23 6.29a.75.75 0 111.04-1.08l4.25 4.25a.75.75 0 010 1.08l-4.25 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                </span>
            </a>
        </div>

        <p class="text-center text-xs text-slate-400">
            Not sure? Either way the strategy lands in the same registry and runs the same backtest — you can always refine its rules and thesis on the detail page.
        </p>
    </div>
</x-app-layout>
