@php
    use App\Domain\Execution\Support\PnlCalculator;

    $totalStrategies = $strategies->count();
    $totalActive     = $strategies->filter(fn ($s) => $s->versions->firstWhere('is_active', true))->count();
    $aggregateOpen   = collect($statsById)->sum(fn ($s) => $s['open']     ?? 0);
    $aggregateTotal  = collect($statsById)->sum(fn ($s) => $s['total']    ?? 0);
@endphp

<div class="space-y-6">
    {{-- Page header --}}
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Strategy Library</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Strategies</h1>
            <p class="mt-1 max-w-xl text-sm text-slate-500">
                Reusable trading approaches. Click into a strategy to publish a new version, log trades, and review performance.
            </p>
        </div>
        <div class="flex items-center gap-2">
            <a
                href="{{ route('strategies.create') }}"
                wire:navigate
                class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700"
            >
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                New journal strategy
            </a>
        </div>
    </div>

    @if (session('status'))
        <div class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
            <span>{{ session('status') }}</span>
        </div>
    @endif

    {{-- Quick summary --}}
    @if ($totalStrategies > 0)
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Total</p>
                <p class="mt-1 text-2xl font-semibold tracking-tight text-slate-900">{{ $totalStrategies }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Active versions</p>
                <p class="mt-1 text-2xl font-semibold tracking-tight text-emerald-600">{{ $totalActive }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Open trades</p>
                <p class="mt-1 text-2xl font-semibold tracking-tight text-primary-700">{{ $aggregateOpen }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Lifetime trades</p>
                <p class="mt-1 text-2xl font-semibold tracking-tight text-slate-900">{{ $aggregateTotal }}</p>
            </div>
        </div>
    @endif

    @if ($strategies->isEmpty())
        <div class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <x-empty-state
                title="No strategies yet"
                description="A strategy is your reusable trading approach. Create one and start logging trades under it."
            >
                <x-slot name="icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-6 w-6">
                        <path d="M3.75 18.75 9 13.5l3 3 7.5-7.5M14.25 9h5.25v5.25"/>
                    </svg>
                </x-slot>
                <x-slot name="action">
                    <a href="{{ route('strategies.create') }}" wire:navigate class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                        Create your first strategy
                    </a>
                </x-slot>
            </x-empty-state>
        </div>
    @else
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($strategies as $strategy)
                @php
                    $stats  = $statsById[$strategy->id];
                    $isWin  = PnlCalculator::isWin($stats['total_pnl']);
                    $isLoss = PnlCalculator::isLoss($stats['total_pnl']);
                    $tone   = $isWin ? 'long' : ($isLoss ? 'short' : 'default');
                    $sign   = $isWin ? '+' : '';
                @endphp
                <x-strategy-card
                    :strategy="$strategy"
                    :stats="$stats"
                    :pnlSign="$sign"
                    :pnlTone="$tone"
                />
            @endforeach
        </div>
    @endif
</div>
