<div class="space-y-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Trader Workspace</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Today&apos;s operating desk</h1>
            <p class="mt-1 max-w-2xl text-sm text-slate-500">
                Manage live executions, start planned trades, and clear post-trade reviews without leaving the workflow.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('executions.create') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700">
                <i class="fas fa-plus text-xs"></i>
                Start Execution
            </a>
            <a href="{{ route('strategies.create') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50">
                <i class="fas fa-sitemap text-xs text-slate-400"></i>
                New Strategy
            </a>
        </div>
    </div>

    <section class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Live Now</p>
            <p class="mt-2 text-2xl font-semibold text-slate-900 tabular-nums">{{ $activeCount }}</p>
            <p class="text-sm text-slate-500">open executions</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Queued</p>
            <p class="mt-2 text-2xl font-semibold text-slate-900 tabular-nums">{{ $plannedCount }}</p>
            <p class="text-sm text-slate-500">planned executions</p>
        </div>
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Reflection</p>
            <p class="mt-2 text-2xl font-semibold text-slate-900 tabular-nums">{{ $needsReviewCount }}</p>
            <p class="text-sm text-slate-500">waiting for review</p>
        </div>
    </section>

    @if ($latestLesson)
        <section class="rounded-xl border border-emerald-100 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
            <div class="flex items-start gap-3">
                <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-white text-emerald-600 ring-1 ring-emerald-100">
                    <i class="fas fa-lightbulb text-xs"></i>
                </span>
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-emerald-700">Latest lesson</p>
                    <p class="mt-1">{{ \Illuminate\Support\Str::limit($latestLesson, 180) }}</p>
                </div>
            </div>
        </section>
    @endif

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <div class="space-y-6 xl:col-span-2">
            @livewire('workspace.active-executions-panel')
            @livewire('workspace.planned-executions-panel')
        </div>
        <div class="space-y-6">
            @livewire('workspace.needs-review-panel')
            @livewire('workspace.recent-lessons-panel')
            {{-- AN-2 Workflow Reflection — operational rhythm awareness (last 7 days) --}}
            @livewire('insights.workflow-reflection-insights')
        </div>
    </div>
</div>
