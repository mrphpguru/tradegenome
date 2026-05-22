@php
    use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
    use Illuminate\Support\Str;

    $fmt = static fn (?string $v): string => $v === null ? '—' : (rtrim(rtrim((string) $v, '0'), '.') ?: '0');
    $signed = static function (?string $v) use ($fmt): string {
        if ($v === null) return '—';
        return (bccomp($v, '0', 8) > 0 ? '+' : '').$fmt($v);
    };
    $pnlTone = static function (?string $v): string {
        if ($v === null) return 'text-slate-900';
        $cmp = bccomp($v, '0', 8);
        return $cmp > 0 ? 'text-emerald-600' : ($cmp < 0 ? 'text-rose-600' : 'text-slate-900');
    };

    $humanize = static fn (string $value): string => ucwords(str_replace('_', ' ', $value));

    $severityDot = static fn (?BehavioralSignalSeverity $sev): string => match ($sev) {
        BehavioralSignalSeverity::Critical,
        BehavioralSignalSeverity::High     => 'bg-rose-500',
        BehavioralSignalSeverity::Medium   => 'bg-amber-500',
        BehavioralSignalSeverity::Low      => 'bg-sky-500',
        default                            => 'bg-slate-400',
    };

    $chipBase   = 'inline-flex items-center justify-center rounded-full px-3 py-1.5 text-xs font-medium ring-1 transition';
    $chipOff    = 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50';
    $chipOn     = 'bg-primary-50 text-primary-700 ring-primary-200';

    $scoreBase  = 'inline-flex h-9 w-9 items-center justify-center rounded-full text-sm font-semibold ring-1 transition tabular-nums';
@endphp

<div class="space-y-6 pb-12">

    {{-- Breadcrumb --}}
    <nav class="flex items-center gap-2 text-xs text-slate-500">
        <a href="{{ route('executions.index') }}" wire:navigate class="hover:text-slate-700">Executions</a>
        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
        <a href="{{ route('executions.show', $execution) }}" wire:navigate class="hover:text-slate-700">#{{ $execution->id }} · {{ $execution->symbol }}</a>
        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
        <span class="font-medium text-slate-700">Review</span>
    </nav>

    {{-- =========================================================
         HEADER + OUTCOME
         ========================================================= --}}
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-col gap-4 px-6 py-5 sm:flex-row sm:items-start sm:justify-between">
            <div class="space-y-1">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Reflect on</p>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">{{ $execution->symbol }} · {{ strtoupper($execution->market->value) }}</h1>
                <p class="text-sm text-slate-500">
                    {{ $execution->strategyVersion->strategy->name }}
                    · v{{ $execution->strategyVersion->version_number }}
                    @if ($execution->closed_at) · closed {{ $execution->closed_at->format('M j · H:i') }} @endif
                </p>
                @if ($isRevision)
                    <p class="text-xs text-sky-700">Revising — version {{ ($review->versions->max('version_number') ?? 0) + 1 }} will be created on save.</p>
                @endif
            </div>
            <div class="grid grid-cols-3 gap-4 sm:min-w-[360px]">
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Net P&L</p>
                    <p class="mt-0.5 font-mono text-lg font-semibold tabular-nums {{ $pnlTone($metrics->netPnl) }}">{{ $signed($metrics->netPnl) }}</p>
                </div>
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">R-Multiple</p>
                    <p class="mt-0.5 font-mono text-lg font-semibold tabular-nums text-slate-900">{{ $execution->realized_r !== null ? $execution->realized_r.'R' : '—' }}</p>
                </div>
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Legs</p>
                    <p class="mt-0.5 font-mono text-lg font-semibold tabular-nums text-slate-900">{{ $execution->legs->count() }}</p>
                </div>
            </div>
        </div>
        @if ($execution->planned_quantity !== null || $execution->planned_entry !== null)
            <div class="grid grid-cols-2 gap-4 border-t border-slate-100 bg-slate-50/50 px-6 py-3 text-xs sm:grid-cols-4">
                <div>
                    <p class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Planned Qty</p>
                    <p class="mt-0.5 font-mono tabular-nums text-slate-700">{{ $fmt($execution->planned_quantity !== null ? (string) $execution->planned_quantity : null) }}<span class="ml-2 text-slate-400">actual {{ $fmt($metrics->totalQuantity) }}</span></p>
                </div>
                <div>
                    <p class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Planned Entry</p>
                    <p class="mt-0.5 font-mono tabular-nums text-slate-700">{{ $fmt($execution->planned_entry !== null ? (string) $execution->planned_entry : null) }}</p>
                </div>
                <div>
                    <p class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Planned Stop</p>
                    <p class="mt-0.5 font-mono tabular-nums text-rose-600">{{ $fmt($execution->planned_stop !== null ? (string) $execution->planned_stop : null) }}</p>
                </div>
                <div>
                    <p class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Planned Target</p>
                    <p class="mt-0.5 font-mono tabular-nums text-emerald-600">{{ $fmt($execution->planned_target !== null ? (string) $execution->planned_target : null) }}</p>
                </div>
            </div>
        @endif
    </section>

    {{-- =========================================================
         AN-2 CONTEXTUAL INSIGHT CARDS
         ========================================================= --}}
    @livewire('insights.execution-insight-cards', ['execution' => $execution], key('insights-'.$execution->id))

    {{-- =========================================================
         FORM
         ========================================================= --}}
    @if ($submitted)
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-col items-center gap-5 px-6 py-12 text-center">
                <span class="flex h-12 w-12 items-center justify-center rounded-full bg-emerald-100 text-emerald-600">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-6 w-6"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                </span>
                <div class="space-y-1">
                    <h2 class="text-lg font-semibold text-slate-900">{{ $isRevision ? 'Revision saved' : 'Reflection saved' }}</h2>
                    <p class="text-sm text-slate-500">The loop is closed.</p>
                </div>
                @if ($lesson_learned)
                    <blockquote class="max-w-md rounded-xl border border-slate-200 bg-slate-50 px-5 py-3 text-sm italic text-slate-700">
                        "{{ $lesson_learned }}"
                    </blockquote>
                @endif
                <div class="flex flex-col gap-2 sm:flex-row">
                    <a href="{{ route('executions.show', $executionId) }}" wire:navigate
                        class="inline-flex items-center justify-center gap-2 rounded-lg bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-primary-500">
                        Return to execution
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                    </a>
                    <a href="{{ route('executions.index') }}" wire:navigate
                        class="inline-flex items-center justify-center rounded-lg border border-slate-200 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                        All executions
                    </a>
                </div>
            </div>
        </section>
    @else
    <form wire:submit.prevent="submit" class="space-y-6">

        {{-- Q: Followed plan? --}}
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="px-6 pt-5">
                <h2 class="text-base font-semibold text-slate-900">Did you follow the plan?</h2>
                <p class="text-xs text-slate-500">Honest answers compound — “partial” is fine and common.</p>
            </header>
            <div class="flex flex-wrap gap-2 px-6 pb-5 pt-3">
                @foreach ($planAdherence as $option)
                    <button type="button"
                        wire:click="toggleField('followed_plan', '{{ $option->value }}')"
                        class="{{ $chipBase }} {{ $followed_plan === $option->value ? $chipOn : $chipOff }}">
                        {{ $humanize($option->value) }}
                    </button>
                @endforeach
            </div>
            @error('followed_plan') <p class="px-6 pb-4 text-xs text-rose-600">{{ $message }}</p> @enderror
        </section>

        {{-- Lesson learned — fast path (always visible) --}}
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="px-6 pt-5">
                <h2 class="text-base font-semibold text-slate-900">Lesson learned</h2>
                <p class="text-xs text-slate-500">One sentence is plenty. What did this trade teach?</p>
            </header>
            <div class="px-6 pb-5 pt-3">
                <textarea wire:model.blur="lesson_learned" rows="3" maxlength="5000"
                    placeholder="One sentence is plenty. What did this trade teach?"
                    class="block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-primary-400 focus:ring-primary-200"></textarea>
                @error('lesson_learned') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
            </div>
        </section>

        {{-- Fast-path submit --}}
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <a href="{{ route('executions.show', $execution) }}" wire:navigate
                class="text-sm font-medium text-slate-500 hover:text-slate-700">
                Skip review
            </a>
            <button type="submit"
                class="inline-flex min-h-[44px] items-center justify-center gap-2 rounded-lg bg-primary-600 px-6 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-400 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                wire:loading.attr="disabled" wire:target="submit">
                <span wire:loading.remove wire:target="submit">{{ $isRevision ? 'Save revision' : 'Submit reflection' }}</span>
                <span wire:loading wire:target="submit">Saving…</span>
            </button>
        </div>

        {{-- Detail section — optional, collapsed by default --}}
        <div x-data="{ expanded: false }">
            <button type="button" @click="expanded = !expanded"
                class="flex w-full items-center justify-center gap-2 rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-3 text-sm font-medium text-slate-600 transition hover:bg-slate-100">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 transition" :class="{ 'rotate-180': expanded }">
                    <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/>
                </svg>
                <span x-text="expanded ? 'Hide additional detail' : 'Add more detail (optional)'"></span>
            </button>

            <div x-show="expanded" x-cloak class="mt-6 space-y-6">

        {{-- Q: Would you take this setup again? --}}
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="px-6 pt-5">
                <h2 class="text-base font-semibold text-slate-900">Would you take this setup again?</h2>
                <p class="text-xs text-slate-500">Outcome aside — was the idea worth repeating?</p>
            </header>
            <div class="flex flex-wrap gap-2 px-6 pb-5 pt-3">
                @foreach ($repeatAnswers as $option)
                    <button type="button"
                        wire:click="toggleField('would_repeat_setup', '{{ $option->value }}')"
                        class="{{ $chipBase }} {{ $would_repeat_setup === $option->value ? $chipOn : $chipOff }}">
                        {{ $humanize($option->value) }}
                    </button>
                @endforeach
            </div>
            @error('would_repeat_setup') <p class="px-6 pb-4 text-xs text-rose-600">{{ $message }}</p> @enderror
        </section>

        {{-- Scores --}}
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="border-b border-slate-100 px-6 py-4">
                <h2 class="text-base font-semibold text-slate-900">Self-scores</h2>
                <p class="text-xs text-slate-500">Quick gut-feel ratings on a 1–5 scale.</p>
            </header>
            <div class="divide-y divide-slate-100">
                @php
                    $scoreRows = [
                        ['confidence_before_trade', 'Confidence before',        'How sure were you at entry?'],
                        ['confidence_after_trade',  'Confidence after',         'After the outcome — still confident in the read?'],
                        ['execution_quality_score', 'Execution quality',        'Timing, sizing, mechanics.'],
                        ['discipline_score',        'Discipline',               'Did you stick to your rules under pressure?'],
                        ['emotion_intensity',       'Emotion intensity',        'How loud was the emotion during the trade?'],
                    ];
                @endphp
                @foreach ($scoreRows as [$field, $label, $hint])
                    <div class="flex flex-col gap-3 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <p class="text-sm font-medium text-slate-800">{{ $label }}</p>
                            <p class="text-xs text-slate-500">{{ $hint }}</p>
                        </div>
                        <div class="flex items-center gap-1.5">
                            @for ($n = 1; $n <= 5; $n++)
                                <button type="button"
                                    wire:click="$set('{{ $field }}', {{ $$field === $n ? 'null' : $n }})"
                                    class="{{ $scoreBase }} {{ $$field === $n ? 'bg-primary-600 text-white ring-primary-600' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50' }}">
                                    {{ $n }}
                                </button>
                            @endfor
                            <button type="button" wire:click="$set('{{ $field }}', null)"
                                class="ml-1 text-[11px] text-slate-400 hover:text-slate-600">
                                clear
                            </button>
                        </div>
                        @error($field) <p class="text-xs text-rose-600 sm:ml-4">{{ $message }}</p> @enderror
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Dominant emotion --}}
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="px-6 pt-5">
                <h2 class="text-base font-semibold text-slate-900">Dominant emotion</h2>
                <p class="text-xs text-slate-500">Pick the one that ran the trade. No wrong answer.</p>
            </header>
            <div class="flex flex-wrap gap-2 px-6 pb-5 pt-3">
                @foreach ($emotions as $option)
                    <button type="button"
                        wire:click="toggleField('dominant_emotion', '{{ $option->value }}')"
                        class="{{ $chipBase }} {{ $dominant_emotion === $option->value ? $chipOn : $chipOff }}">
                        {{ $humanize($option->value) }}
                    </button>
                @endforeach
            </div>
            @error('dominant_emotion') <p class="px-6 pb-4 text-xs text-rose-600">{{ $message }}</p> @enderror
        </section>

        {{-- Mistake / Strength type --}}
        <section class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <div class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="px-6 pt-5">
                    <h2 class="text-base font-semibold text-slate-900">Biggest mistake</h2>
                    <p class="text-xs text-slate-500">Where did the trade go off rails, if anywhere?</p>
                </header>
                <div class="flex flex-wrap gap-2 px-6 py-3">
                    @foreach ($mistakeTypes as $option)
                        <button type="button"
                            wire:click="toggleField('biggest_mistake_type', '{{ $option->value }}')"
                            class="{{ $chipBase }} {{ $biggest_mistake_type === $option->value ? $chipOn : $chipOff }}">
                            {{ $humanize($option->value) }}
                        </button>
                    @endforeach
                </div>
                <div class="px-6 pb-5">
                    <textarea wire:model.blur="biggest_mistake" rows="2" maxlength="5000"
                        placeholder="Optional — what specifically went wrong?"
                        class="block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-primary-400 focus:ring-primary-200"></textarea>
                    @error('biggest_mistake') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="px-6 pt-5">
                    <h2 class="text-base font-semibold text-slate-900">Biggest strength</h2>
                    <p class="text-xs text-slate-500">Even on losers there's usually one thing done right.</p>
                </header>
                <div class="flex flex-wrap gap-2 px-6 py-3">
                    @foreach ($strengthTypes as $option)
                        <button type="button"
                            wire:click="toggleField('biggest_strength_type', '{{ $option->value }}')"
                            class="{{ $chipBase }} {{ $biggest_strength_type === $option->value ? $chipOn : $chipOff }}">
                            {{ $humanize($option->value) }}
                        </button>
                    @endforeach
                </div>
                <div class="px-6 pb-5">
                    <textarea wire:model.blur="biggest_strength" rows="2" maxlength="5000"
                        placeholder="Optional — what worked?"
                        class="block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-primary-400 focus:ring-primary-200"></textarea>
                    @error('biggest_strength') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>
        </section>

        {{-- Evidence (read-only — uploads happen on the workspace) --}}
        @if ($evidence->isNotEmpty())
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="border-b border-slate-100 px-6 py-4">
                    <h2 class="text-base font-semibold text-slate-900">Evidence</h2>
                    <p class="text-xs text-slate-500">Visual context from the trade. Manage uploads on the execution workspace.</p>
                </header>
                <ul class="grid grid-cols-2 gap-3 px-6 py-4 sm:grid-cols-3 lg:grid-cols-4">
                    @foreach ($evidence as $ev)
                        <li class="overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
                            @if ($ev->isImage())
                                <a href="{{ route('evidence.file', $ev) }}" target="_blank" rel="noopener" class="block aspect-video w-full overflow-hidden bg-slate-200">
                                    <img src="{{ route('evidence.file', $ev) }}" alt="{{ $ev->caption ?? $ev->original_name }}"
                                        class="h-full w-full object-cover" loading="lazy">
                                </a>
                            @endif
                            <div class="space-y-1 px-2 py-2">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="inline-flex rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-slate-600">{{ $ev->category->label() }}</span>
                                    <span class="font-mono text-[10px] tabular-nums text-slate-500">{{ $ev->captured_at->format('M j · H:i') }}</span>
                                </div>
                                @if ($ev->caption)
                                    <p class="line-clamp-2 text-[11px] text-slate-600">{{ $ev->caption }}</p>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        {{-- Behavioral signals review --}}
        @if ($signals->isNotEmpty())
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="border-b border-slate-100 px-6 py-4">
                    <div class="flex items-center gap-2">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-amber-500"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495z" clip-rule="evenodd"/></svg>
                        <h2 class="text-base font-semibold text-slate-900">Signals we noticed</h2>
                    </div>
                    <p class="mt-1 text-xs text-slate-500">These are observations, not verdicts. Agree or disagree — your call.</p>
                </header>
                <ul class="divide-y divide-slate-100">
                    @foreach ($signals as $signal)
                        @php
                            $signalKey = $signal->type->value;
                            $resp = $signal_responses[$signalKey]['trader_response'] ?? null;
                        @endphp
                        <li class="px-6 py-4">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-2">
                                        <span class="h-2 w-2 shrink-0 rounded-full {{ $severityDot($signal->severity) }}"></span>
                                        <p class="text-sm font-semibold text-slate-800">{{ $humanize($signalKey) }}</p>
                                    </div>
                                    <p class="mt-0.5 text-[11px] uppercase tracking-wider text-slate-400">
                                        {{ $humanize($signal->category->value) }}
                                        · {{ $signal->detected_at?->format('M j · H:i') ?? '—' }}
                                    </p>
                                </div>
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach (['confirmed' => 'Agree', 'rejected' => 'Disagree'] as $value => $label)
                                        <button type="button"
                                            wire:click="setSignalResponse('{{ $signalKey }}', '{{ $value }}')"
                                            class="{{ $chipBase }} {{ $resp === $value ? $chipOn : $chipOff }}">
                                            {{ $label }}
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                            @if ($resp === 'rejected')
                                <div class="mt-3">
                                    <textarea wire:model.blur="signal_responses.{{ $signalKey }}.note" rows="2" maxlength="1000"
                                        placeholder="Optional — why does this not apply?"
                                        class="block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-primary-400 focus:ring-primary-200"></textarea>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        {{-- Freeform reflection --}}
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="border-b border-slate-100 px-6 py-4">
                <h2 class="text-base font-semibold text-slate-900">More reflection</h2>
                <p class="text-xs text-slate-500">Two optional prompts. Skip what doesn't fit.</p>
            </header>
            <div class="divide-y divide-slate-100">
                <div class="px-6 py-4">
                    <label class="block text-sm font-medium text-slate-700">What you'll do differently next time</label>
                    <textarea wire:model.blur="improvement_intent" rows="3" maxlength="5000"
                        placeholder="Specific intent &gt; vague resolution."
                        class="mt-2 block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-primary-400 focus:ring-primary-200"></textarea>
                    @error('improvement_intent') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div class="px-6 py-4">
                    <label class="block text-sm font-medium text-slate-700">Anything else</label>
                    <textarea wire:model.blur="freeform_reflection" rows="3" maxlength="5000"
                        placeholder="Free space. Context, gripes, observations."
                        class="mt-2 block w-full rounded-lg border-slate-200 text-sm shadow-sm focus:border-primary-400 focus:ring-primary-200"></textarea>
                    @error('freeform_reflection') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>
        </section>

        {{-- Submit (also at bottom when detail is expanded) --}}
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-end">
            <button type="submit"
                class="inline-flex min-h-[44px] items-center justify-center gap-2 rounded-lg bg-primary-600 px-6 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-400 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                wire:loading.attr="disabled" wire:target="submit">
                <span wire:loading.remove wire:target="submit">{{ $isRevision ? 'Save revision' : 'Submit reflection' }}</span>
                <span wire:loading wire:target="submit">Saving…</span>
            </button>
        </div>

            </div>{{-- /x-show="expanded" --}}
        </div>{{-- /detail x-data --}}
    </form>
    @endif{{-- /$submitted --}}

    {{-- =========================================================
         VERSION HISTORY (collapsed by default — minimal noise)
         ========================================================= --}}
    @if ($history->isNotEmpty())
        <section x-data="{ open: false }" class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <button type="button" @click="open = !open"
                class="flex w-full items-center justify-between px-6 py-4 text-left">
                <div>
                    <h2 class="text-sm font-semibold text-slate-700">Earlier reflections</h2>
                    <p class="text-xs text-slate-500">{{ $history->count() }} {{ Str::plural('version', $history->count()) }} on record · append-only history</p>
                </div>
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400 transition" :class="{ 'rotate-180': open }">
                    <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd"/>
                </svg>
            </button>
            <div x-show="open" x-cloak class="divide-y divide-slate-100 border-t border-slate-100">
                @foreach ($history as $past)
                    <article class="space-y-2 px-6 py-4 text-sm">
                        <div class="flex items-baseline justify-between">
                            <p class="font-semibold text-slate-800">v{{ $past->version_number }}</p>
                            <p class="font-mono text-xs tabular-nums text-slate-500">{{ optional($past->submitted_at)->format('M j, Y · H:i') }}</p>
                        </div>
                        <dl class="grid grid-cols-2 gap-x-4 gap-y-1 text-xs text-slate-600 sm:grid-cols-3">
                            @if ($past->followed_plan)
                                <div><dt class="text-slate-400">Followed plan</dt><dd class="font-medium text-slate-700">{{ $humanize($past->followed_plan->value) }}</dd></div>
                            @endif
                            @if ($past->would_repeat_setup)
                                <div><dt class="text-slate-400">Repeat setup</dt><dd class="font-medium text-slate-700">{{ $humanize($past->would_repeat_setup->value) }}</dd></div>
                            @endif
                            @if ($past->dominant_emotion)
                                <div><dt class="text-slate-400">Emotion</dt><dd class="font-medium text-slate-700">{{ $humanize($past->dominant_emotion->value) }}</dd></div>
                            @endif
                            @if ($past->discipline_score !== null)
                                <div><dt class="text-slate-400">Discipline</dt><dd class="font-medium text-slate-700">{{ $past->discipline_score }}/5</dd></div>
                            @endif
                            @if ($past->execution_quality_score !== null)
                                <div><dt class="text-slate-400">Quality</dt><dd class="font-medium text-slate-700">{{ $past->execution_quality_score }}/5</dd></div>
                            @endif
                            @if ($past->confidence_after_trade !== null)
                                <div><dt class="text-slate-400">Confidence after</dt><dd class="font-medium text-slate-700">{{ $past->confidence_after_trade }}/5</dd></div>
                            @endif
                        </dl>
                        @if ($past->lesson_learned)
                            <p class="mt-1 text-sm italic text-slate-600">“{{ Str::limit($past->lesson_learned, 280) }}”</p>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @endif
</div>
