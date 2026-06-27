@php
    use App\Domain\Validation\Enums\VerdictOutcome;
    use App\Domain\Validation\Enums\DeployVerdict;

    // Full literal class strings (Tailwind JIT can't see interpolated colour fragments).
    $chip = fn (VerdictOutcome $o) => match ($o) {
        VerdictOutcome::Supported    => ['badge' => 'bg-emerald-50 text-emerald-700', 'glyph' => '✓'],
        VerdictOutcome::NotSupported => ['badge' => 'bg-rose-50 text-rose-700', 'glyph' => '✗'],
        VerdictOutcome::Caution      => ['badge' => 'bg-amber-50 text-amber-700', 'glyph' => '⚠'],
        default                      => ['badge' => 'bg-slate-100 text-slate-600', 'glyph' => '–'],
    };
@endphp

<div class="space-y-5">

    @if ($error)
        {{-- ── No evidence yet ─────────────────────────────────── --}}
        <section class="rounded-2xl border border-dashed border-slate-200 bg-white px-5 py-16 text-center shadow-sm">
            <div class="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-slate-100 text-slate-400">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="h-5 w-5"><path stroke-linecap="round" stroke-linejoin="round" d="M3 3v18h18M7 14l4-4 3 3 5-6"/></svg>
            </div>
            <p class="mt-3 text-sm font-medium text-slate-600">Not yet — no backtest evidence</p>
            <p class="mt-1 text-xs text-slate-400">{{ $error }}</p>
        </section>

    @elseif ($report === null || ! $report->hasThesis)
        {{-- ── No pre-registered thesis ────────────────────────── --}}
        <section class="rounded-2xl border border-dashed border-slate-200 bg-white px-5 py-16 text-center shadow-sm">
            <div class="mx-auto flex h-11 w-11 items-center justify-center rounded-full bg-amber-50 text-amber-500">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" class="h-5 w-5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.86l-8.05 14A1.5 1.5 0 0 0 3.55 20h16.9a1.5 1.5 0 0 0 1.3-2.14l-8.05-14a1.5 1.5 0 0 0-2.6 0Z"/></svg>
            </div>
            <p class="mt-3 text-sm font-medium text-slate-600">No Strategy Thesis to grade</p>
            <p class="mt-1 text-xs text-slate-400">This review confronts a pre-registered thesis with reality. Lock one in the wizard first.</p>
            <a href="{{ route('lab.wizard') }}" wire:navigate class="mt-4 inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700">Create a thesis</a>
        </section>

    @elseif (! $report->hasEvidence)
        <section class="rounded-2xl border border-dashed border-slate-200 bg-white px-5 py-16 text-center shadow-sm">
            <p class="text-sm font-medium text-slate-600">No trades in the backtest window</p>
            <p class="mt-1 text-xs text-slate-400">Widen the window or adjust the rules — there is nothing to grade yet.</p>
        </section>

    @else
        @php
            $deploy = match ($report->overall) {
                DeployVerdict::Deploy       => ['wrap' => 'border-emerald-200 bg-emerald-50/40', 'rule' => 'border-emerald-100', 'badge' => 'bg-emerald-100 text-emerald-700', 'dot' => 'bg-emerald-500', 'label' => 'Deploy'],
                DeployVerdict::DoNotDeploy  => ['wrap' => 'border-rose-200 bg-rose-50/40', 'rule' => 'border-rose-100', 'badge' => 'bg-rose-100 text-rose-700', 'dot' => 'bg-rose-500', 'label' => 'Do not deploy'],
                DeployVerdict::Inconclusive => ['wrap' => 'border-amber-200 bg-amber-50/40', 'rule' => 'border-amber-100', 'badge' => 'bg-amber-100 text-amber-700', 'dot' => 'bg-amber-500', 'label' => 'Inconclusive'],
            };
            $gap = $report->confidenceGap();
        @endphp

        {{-- ── Overall capital decision ────────────────────────── --}}
        <section class="rounded-2xl border {{ $deploy['wrap'] }} p-5 shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2.5">
                    <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Overall</span>
                    <span class="inline-flex items-center gap-1.5 rounded-full {{ $deploy['badge'] }} px-3 py-1 text-sm font-semibold">
                        <span class="h-1.5 w-1.5 rounded-full {{ $deploy['dot'] }}"></span>{{ $deploy['label'] }}
                    </span>
                </div>
                <span class="text-xs text-slate-400">based on {{ $report->tradeCount }} backtest trades</span>
            </div>
            <p class="mt-3 text-sm leading-relaxed text-slate-700">{{ $report->overallNote }}</p>

            @if ($report->confidenceAfter !== null)
                <div class="mt-4 flex flex-wrap items-center gap-x-3 gap-y-1.5 border-t {{ $deploy['rule'] }} pt-3 text-sm">
                    <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Confidence</span>
                    <span class="text-slate-600">declared <span class="font-semibold text-slate-900">{{ $report->confidenceBefore }}/10</span></span>
                    <span class="text-slate-300">→</span>
                    <span class="text-slate-600">reality <span class="font-semibold text-slate-900">{{ $report->confidenceAfter }}/10</span></span>
                    @if ($gap !== null && abs($gap) >= 2)
                        <span class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700">
                            {{ $gap > 0 ? 'overconfident on this one' : 'underconfident on this one' }}
                        </span>
                    @elseif ($gap !== null)
                        <span class="inline-flex items-center rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-700">well calibrated</span>
                    @endif
                </div>
            @endif
        </section>

        {{-- ── Journal bridge: commit this verdict to the Learning Ledger ── --}}
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white px-5 py-3 shadow-sm">
            @if ($recordedAt)
                <span class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0l-3.5-3.5a1 1 0 011.4-1.4l2.8 2.79 6.8-6.79a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                    Recorded to your Learning Ledger on {{ \Illuminate\Support\Carbon::parse($recordedAt)->format('d M Y') }} — immutable
                </span>
            @else
                <p class="text-xs text-slate-500">Commit this verdict to your <span class="font-medium text-slate-700">Learning Ledger</span> — an immutable record that feeds your calibration over time.</p>
                <button type="button" wire:click="recordVerdict" wire:loading.attr="disabled"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-700 disabled:opacity-50">
                    <span wire:loading.remove wire:target="recordVerdict">Record to ledger</span>
                    <span wire:loading wire:target="recordVerdict">Recording…</span>
                </button>
            @endif
        </div>

        {{-- ── Line-by-line: what I signed · what happened · verdict ── --}}
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="hidden grid-cols-[1.1fr_1fr_1fr_auto] gap-4 border-b border-slate-100 px-5 py-3 text-[11px] font-semibold uppercase tracking-wide text-slate-400 sm:grid">
                <span></span><span>What I signed</span><span>What happened</span><span class="text-right">Verdict</span>
            </div>
            <ul class="divide-y divide-slate-100">
                @foreach ($report->rows as $row)
                    @php $c = $chip($row->outcome); @endphp
                    <li class="grid grid-cols-1 gap-1.5 px-5 py-3 sm:grid-cols-[1.1fr_1fr_1fr_auto] sm:items-center sm:gap-4">
                        <span class="text-sm font-medium text-slate-800">{{ $row->category }}</span>
                        <span class="text-sm text-slate-500"><span class="text-[10px] uppercase text-slate-300 sm:hidden">signed: </span>{{ $row->declared ?? '—' }}</span>
                        <span class="text-sm text-slate-700"><span class="text-[10px] uppercase text-slate-300 sm:hidden">actual: </span>{{ $row->actual ?? '—' }}</span>
                        <div class="flex flex-col items-start gap-0.5 sm:items-end">
                            <span class="inline-flex items-center gap-1 rounded-full {{ $c['badge'] }} px-2 py-0.5 text-xs font-medium">
                                {{ $c['glyph'] }} {{ $row->outcome->label() }}
                            </span>
                            @if ($row->note)
                                <span class="text-[11px] text-slate-400 sm:text-right">{{ $row->note }}</span>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>

        <p class="px-1 text-[11px] text-slate-400">
            Read-only and descriptive — every line traces to a backtest output. Forward-test lines (deviation) and the
            cross-study edge profile activate as those inputs land.
        </p>
    @endif
</div>
