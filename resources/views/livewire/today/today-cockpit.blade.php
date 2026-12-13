@php
    use App\Domain\Analytics\DTOs\MetricValue;

    $fmtPnl = function (float $v): string {
        $sign = $v < 0 ? '-' : '';
        return $sign.'₹'.number_format(abs($v), 2);
    };
    $fmtMetric = function (?MetricValue $m): string {
        if ($m === null || ! $m->hasSamples()) {
            return '—';
        }
        return match ($m->unit) {
            'pct'     => number_format((float) $m->value, 1).'%',
            'r'       => number_format((float) $m->value, 2).'R',
            'inr'     => '₹'.number_format((float) $m->value, 0),
            'minutes' => number_format((float) $m->value, 0).'m',
            default   => $m->value,
        };
    };
@endphp

<div class="space-y-6">

    {{-- Sticky header: date navigation + day P&L --}}
    <div>
        <div class="flex items-center justify-between rounded-2xl border border-slate-200 bg-white shadow-sm px-4 py-3">
            <div class="flex items-center gap-2">
                <button wire:click="previousDay" class="px-2 py-1 rounded hover:bg-gray-100 text-gray-600" aria-label="Previous day">&larr;</button>
                <div>
                    <div class="text-lg font-semibold text-gray-900">{{ $dateLabel }}</div>
                    <div class="text-xs text-gray-500">{{ $isToday ? 'Today' : 'Trading day' }}</div>
                </div>
                <button wire:click="nextDay" class="px-2 py-1 rounded hover:bg-gray-100 text-gray-600" aria-label="Next day">&rarr;</button>
                @unless ($isToday)
                    <button wire:click="goToToday" class="ml-2 text-xs px-2 py-1 rounded border border-gray-300 text-gray-600 hover:bg-gray-50">Jump to today</button>
                @endunless
            </div>
            <div class="text-right">
                <div class="text-xs text-gray-500 uppercase tracking-wide">Day realized P&amp;L</div>
                <div class="text-xl font-bold {{ $cockpit->dayRealizedPnl < 0 ? 'text-red-600' : 'text-green-600' }}">
                    {{ $fmtPnl($cockpit->dayRealizedPnl) }}
                </div>
            </div>
        </div>
    </div>

    {{-- ============ PROCESS SCORECARD ============ --}}
    @php
        $sc = $cockpit->scorecard;
        $band = function (?int $v): string {
            if ($v === null) return 'text-gray-300';
            if ($v >= 67) return 'text-emerald-600';
            if ($v >= 34) return 'text-amber-600';
            return 'text-rose-600';
        };
        $barBand = function (?int $v): string {
            if ($v === null) return 'bg-gray-200';
            if ($v >= 67) return 'bg-emerald-500';
            if ($v >= 34) return 'bg-amber-500';
            return 'bg-rose-500';
        };
    @endphp
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
            <h2 class="text-sm font-semibold text-gray-700 uppercase tracking-wide">Process scorecard</h2>
            <span class="text-[11px] text-gray-400">Process quality, not P&amp;L · {{ $sc->applicableCount }} of {{ count($sc->dimensions) }} dimensions apply</span>
        </div>
        <div class="p-4 flex flex-col md:flex-row md:items-center gap-6">
            <div class="flex items-center gap-3 shrink-0">
                <div class="text-5xl font-bold {{ $band($sc->overall) }}">{{ $sc->overall ?? '—' }}</div>
                <div class="text-xs text-gray-400 leading-tight">/ 100<br>today</div>
            </div>
            <div class="flex-1 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                @foreach ($sc->dimensions as $dim)
                    <div title="{{ $dim->detail }}">
                        <div class="flex items-center justify-between text-xs">
                            <span class="text-gray-600">{{ $dim->label }}</span>
                            <span class="font-semibold {{ $band($dim->score) }}">{{ $dim->isApplicable() ? $dim->score : '—' }}</span>
                        </div>
                        <div class="mt-1 h-1.5 rounded bg-gray-100 overflow-hidden">
                            <div class="h-full {{ $barBand($dim->score) }}" style="width: {{ $dim->score ?? 0 }}%"></div>
                        </div>
                        <p class="mt-1 text-[10px] text-gray-400 leading-snug">{{ $dim->detail }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ============ MORNING — Preparation ============ --}}
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
            <h2 class="text-sm font-semibold text-gray-700 uppercase tracking-wide">Morning — Plan the day</h2>
            @if (session('prep-saved'))
                <span class="text-xs text-green-600">{{ session('prep-saved') }}</span>
            @endif
        </div>

        <div class="p-4 grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="space-y-3">
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Market bias</label>
                    <div class="flex gap-2">
                        @foreach ($biases as $bias)
                            <button type="button" wire:click="$set('marketBias', '{{ $marketBias === $bias->value ? '' : $bias->value }}')"
                                class="px-3 py-1.5 rounded text-sm border {{ $marketBias === $bias->value ? $bias->badgeClass().' border-transparent' : 'border-gray-300 text-gray-600 hover:bg-gray-50' }}">
                                {{ $bias->label() }}
                            </button>
                        @endforeach
                    </div>
                    @error('marketBias') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Conviction</label>
                    <div class="flex gap-2">
                        @foreach ($confidenceOptions as $opt)
                            <button type="button" wire:click="$set('biasConfidence', {{ $biasConfidence === $opt ? 'null' : $opt }})"
                                class="px-3 py-1.5 rounded text-sm border {{ $biasConfidence === $opt ? 'bg-indigo-600 text-white border-transparent' : 'border-gray-300 text-gray-600 hover:bg-gray-50' }}">
                                {{ $opt }}%
                            </button>
                        @endforeach
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Watchlist <span class="text-gray-400">(comma separated)</span></label>
                    <input type="text" wire:model="watchlist" placeholder="NIFTY, BANKNIFTY, CRUDEOIL"
                        class="w-full rounded border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                </div>
            </div>

            <div class="space-y-3">
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">News / context</label>
                    <textarea wire:model="newsSummary" rows="3" placeholder="FII/DII, global cues, events…"
                        class="w-full rounded border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"></textarea>
                    @error('newsSummary') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Notes</label>
                    <textarea wire:model="notes" rows="2" placeholder="Anything else on your mind pre-market…"
                        class="w-full rounded border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"></textarea>
                </div>
            </div>
        </div>

        <div class="px-4 pb-4">
            <button wire:click="savePreparation" class="px-4 py-2 bg-indigo-600 text-white text-sm rounded hover:bg-indigo-700">
                Save preparation
            </button>
        </div>

        {{-- Trade plans --}}
        <div class="px-4 pb-4 space-y-4">
            <h3 class="text-xs font-semibold text-gray-500 uppercase tracking-wide">Trade plans</h3>

            @forelse ($cockpit->plans as $plan)
                <div class="border border-gray-200 rounded-lg p-3">
                    <div class="flex items-start justify-between">
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="font-semibold text-gray-900">{{ $plan->symbol }}</span>
                                @if ($plan->market)<span class="text-xs text-gray-400 uppercase">{{ $plan->market->value }}</span>@endif
                                @if ($plan->bias)<span class="text-xs px-2 py-0.5 rounded {{ $plan->bias->badgeClass() }}">{{ $plan->bias->label() }}</span>@endif
                                @if ($plan->strategyVersion?->strategy)
                                    <span class="text-xs text-indigo-600">{{ $plan->strategyVersion->strategy->name }}</span>
                                @endif
                            </div>
                            @if ($plan->support || $plan->resistance)
                                <div class="text-xs text-gray-500 mt-1">
                                    @if ($plan->support) S: {{ rtrim(rtrim($plan->support, '0'), '.') }} @endif
                                    @if ($plan->resistance) · R: {{ rtrim(rtrim($plan->resistance, '0'), '.') }} @endif
                                </div>
                            @endif
                        </div>
                        <div class="flex items-center gap-3">
                            <a href="{{ route('executions.create', ['plan' => $plan->id]) }}" wire:navigate class="text-xs text-indigo-600 hover:underline">Plan a trade &rarr;</a>
                            <button wire:click="removePlan({{ $plan->id }})" wire:confirm="Remove this plan?" class="text-xs text-gray-400 hover:text-red-600">Remove</button>
                        </div>
                    </div>

                    {{-- Pre-trade intelligence: the trader's own trailing baseline for this strategy --}}
                    @php $intel = $cockpit->planIntel[$plan->id] ?? null; @endphp
                    @if ($plan->strategyVersion?->strategy)
                        <div class="mt-2 rounded bg-indigo-50 px-3 py-2 text-xs text-indigo-900">
                            @if ($intel && $intel->sampleSize >= 5)
                                <span class="font-medium">Your history with this strategy (trailing 90d, n={{ $intel->sampleSize }}):</span>
                                win rate {{ $fmtMetric($intel->winRate) }} ·
                                expectancy {{ $fmtMetric($intel->expectancy) }} ·
                                avg {{ $fmtMetric($intel->averageR) }}
                            @else
                                Not enough data yet (n={{ $intel?->sampleSize ?? 0 }}, need 5) to summarize this strategy.
                            @endif
                        </div>
                    @endif

                    {{-- Scenarios --}}
                    <div class="mt-3 space-y-2">
                        @foreach ($plan->scenarios as $scenario)
                            <div class="flex items-center justify-between text-sm bg-gray-50 rounded px-3 py-2">
                                <div class="flex items-center gap-2">
                                    <span class="text-xs px-2 py-0.5 rounded {{ $scenario->type->badgeClass() }}">{{ $scenario->type->label() }}</span>
                                    @if ($scenario->conditions)<span class="text-gray-600">{{ $scenario->conditions }}</span>@endif
                                    @if ($scenario->entry || $scenario->stop || $scenario->target)
                                        <span class="text-xs text-gray-500">
                                            E {{ rtrim(rtrim((string) $scenario->entry, '0'), '.') ?: '—' }} /
                                            SL {{ rtrim(rtrim((string) $scenario->stop, '0'), '.') ?: '—' }} /
                                            T {{ rtrim(rtrim((string) $scenario->target, '0'), '.') ?: '—' }}
                                            @if ($scenario->riskReward()) · {{ $scenario->riskReward() }}R @endif
                                        </span>
                                    @endif
                                </div>
                                <button wire:click="removeScenario({{ $scenario->id }})" class="text-xs text-gray-400 hover:text-red-600">&times;</button>
                            </div>
                        @endforeach
                    </div>

                    {{-- Executions taken against this plan (plan → outcome bridge) --}}
                    @if ($plan->executions->isNotEmpty())
                        <div class="mt-3 border-t border-gray-100 pt-2">
                            <div class="text-[11px] uppercase tracking-wide text-gray-400 mb-1">Taken against this plan</div>
                            @foreach ($plan->executions as $taken)
                                <a href="{{ route('executions.show', $taken) }}" wire:navigate class="flex items-center justify-between text-sm py-1 hover:text-indigo-600">
                                    <span class="flex items-center gap-2">
                                        <span class="font-medium text-gray-900">{{ $taken->symbol }}</span>
                                        <span class="text-[11px] px-1.5 py-0.5 rounded bg-gray-100 text-gray-500">{{ $taken->status->value }}</span>
                                    </span>
                                    @if ($taken->status->value === 'closed')
                                        <span class="font-semibold {{ (float) $taken->realized_pnl < 0 ? 'text-red-600' : 'text-green-600' }}">{{ $fmtPnl((float) $taken->realized_pnl) }}</span>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    @endif

                    {{-- Add scenario --}}
                    <div class="mt-2 grid grid-cols-2 md:grid-cols-6 gap-2 items-center">
                        <select wire:model="scenarioType.{{ $plan->id }}" class="col-span-2 md:col-span-1 rounded border-gray-300 text-xs">
                            <option value="">Scenario…</option>
                            @foreach ($scenarioTypes as $st)
                                <option value="{{ $st->value }}">{{ $st->label() }}</option>
                            @endforeach
                        </select>
                        <input type="text" wire:model="scenarioConditions.{{ $plan->id }}" placeholder="Condition" class="col-span-2 md:col-span-2 rounded border-gray-300 text-xs">
                        <input type="text" wire:model="scenarioEntry.{{ $plan->id }}" placeholder="Entry" class="rounded border-gray-300 text-xs">
                        <input type="text" wire:model="scenarioStop.{{ $plan->id }}" placeholder="SL" class="rounded border-gray-300 text-xs">
                        <input type="text" wire:model="scenarioTarget.{{ $plan->id }}" placeholder="Target" class="rounded border-gray-300 text-xs">
                        <button wire:click="addScenario({{ $plan->id }})" class="col-span-2 md:col-span-6 text-xs px-3 py-1.5 rounded border border-indigo-300 text-indigo-700 hover:bg-indigo-50">+ Add scenario</button>
                    </div>
                    @error("scenarioType.{$plan->id}") <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>
            @empty
                <p class="text-sm text-gray-400">No plans yet. Add one below.</p>
            @endforelse

            {{-- Add plan --}}
            <div class="border border-dashed border-gray-300 rounded-lg p-3 grid grid-cols-2 md:grid-cols-6 gap-2 items-end">
                <div class="col-span-2 md:col-span-1">
                    <label class="block text-[11px] text-gray-500 mb-1">Symbol</label>
                    <input type="text" wire:model="planSymbol" placeholder="BANKNIFTY" class="w-full rounded border-gray-300 text-xs">
                </div>
                <div>
                    <label class="block text-[11px] text-gray-500 mb-1">Market</label>
                    <select wire:model="planMarket" class="w-full rounded border-gray-300 text-xs">
                        <option value="">—</option>
                        @foreach ($markets as $m)<option value="{{ $m->value }}">{{ strtoupper($m->value) }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] text-gray-500 mb-1">Strategy</label>
                    <select wire:model="planStrategyVersionId" class="w-full rounded border-gray-300 text-xs">
                        <option value="">—</option>
                        @foreach ($strategies as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] text-gray-500 mb-1">Bias</label>
                    <select wire:model="planBias" class="w-full rounded border-gray-300 text-xs">
                        <option value="">—</option>
                        @foreach ($biases as $b)<option value="{{ $b->value }}">{{ $b->label() }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] text-gray-500 mb-1">Support</label>
                    <input type="text" wire:model="planSupport" class="w-full rounded border-gray-300 text-xs">
                </div>
                <div>
                    <label class="block text-[11px] text-gray-500 mb-1">Resistance</label>
                    <input type="text" wire:model="planResistance" class="w-full rounded border-gray-300 text-xs">
                </div>
                <div class="col-span-2 md:col-span-6">
                    <button wire:click="addPlan" class="text-xs px-3 py-1.5 rounded bg-gray-800 text-white hover:bg-gray-900">+ Add trade plan</button>
                    @error('planSymbol') <span class="text-xs text-red-600 ml-2">{{ $message }}</span> @enderror
                </div>
            </div>
        </div>
    </section>

    {{-- ============ LIVE — open / planned ============ --}}
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="px-4 py-3 border-b border-gray-100">
            <h2 class="text-sm font-semibold text-gray-700 uppercase tracking-wide">Live — Open &amp; planned</h2>
        </div>
        <div class="p-4 grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <h3 class="text-xs font-semibold text-gray-500 uppercase mb-2">Open ({{ $cockpit->openExecutions->count() }})</h3>
                @forelse ($cockpit->openExecutions as $ex)
                    <div class="border border-gray-200 rounded px-3 py-2 mb-2">
                        <a href="{{ route('executions.show', $ex) }}" wire:navigate class="flex justify-between text-sm hover:text-indigo-600">
                            <span class="font-medium text-gray-900">{{ $ex->symbol }}</span>
                            <span class="text-xs text-gray-400">{{ $ex->strategyVersion?->strategy?->name }}</span>
                        </a>
                        @livewire('executions.execution-checklist-form', ['executionId' => $ex->id], key('chk-open-'.$ex->id))
                    </div>
                @empty
                    <p class="text-sm text-gray-400">Nothing open.</p>
                @endforelse
            </div>
            <div>
                <h3 class="text-xs font-semibold text-gray-500 uppercase mb-2">Planned ({{ $cockpit->plannedExecutions->count() }})</h3>
                @forelse ($cockpit->plannedExecutions as $ex)
                    <div class="border border-gray-200 rounded px-3 py-2 mb-2">
                        <a href="{{ route('executions.show', $ex) }}" wire:navigate class="flex justify-between text-sm hover:text-indigo-600">
                            <span class="font-medium text-gray-900">{{ $ex->symbol }}</span>
                            <span class="text-xs text-gray-400">{{ $ex->strategyVersion?->strategy?->name }}</span>
                        </a>
                        @livewire('executions.execution-checklist-form', ['executionId' => $ex->id], key('chk-planned-'.$ex->id))
                    </div>
                @empty
                    <p class="text-sm text-gray-400">Nothing planned.</p>
                @endforelse
            </div>
        </div>
    </section>

    {{-- ============ EVENING — closed today / review ============ --}}
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
            <h2 class="text-sm font-semibold text-gray-700 uppercase tracking-wide">Evening — Review &amp; learn</h2>
            @if ($cockpit->needsReviewCount > 0)
                <span class="text-xs text-amber-600">{{ $cockpit->needsReviewCount }} awaiting review</span>
            @endif
        </div>
        <div class="p-4 space-y-2">
            @forelse ($cockpit->closedToday as $ex)
                <div class="flex items-center justify-between border border-gray-200 rounded px-3 py-2">
                    <div class="flex items-center gap-2 text-sm">
                        <span class="font-medium text-gray-900">{{ $ex->symbol }}</span>
                        <span class="text-xs text-gray-400">{{ $ex->strategyVersion?->strategy?->name }}</span>
                        @if ($ex->aiInsights->isNotEmpty())
                            <span class="text-[11px] px-1.5 py-0.5 rounded bg-purple-100 text-purple-700">AI insight</span>
                        @endif
                    </div>
                    <div class="flex items-center gap-3">
                        <span class="text-sm font-semibold {{ (float) $ex->realized_pnl < 0 ? 'text-red-600' : 'text-green-600' }}">
                            {{ $fmtPnl((float) $ex->realized_pnl) }}
                        </span>
                        @if ($ex->executionReview && $ex->executionReview->current_version_id)
                            <a href="{{ route('executions.review', $ex) }}" wire:navigate class="text-xs text-gray-500 hover:text-indigo-600">Reviewed</a>
                        @else
                            <a href="{{ route('executions.review', $ex) }}" wire:navigate class="text-xs px-2 py-1 rounded bg-amber-50 text-amber-700 hover:bg-amber-100">Review</a>
                        @endif
                    </div>
                </div>
            @empty
                <p class="text-sm text-gray-400">Nothing closed on this day.</p>
            @endforelse

            @if ($cockpit->latestLesson)
                <div class="mt-3 rounded bg-gray-50 px-3 py-2 text-sm text-gray-600">
                    <span class="text-xs uppercase tracking-wide text-gray-400">Most recent lesson</span>
                    <p class="mt-1">{{ $cockpit->latestLesson }}</p>
                </div>
            @endif
        </div>
    </section>

    {{-- ============ PERIODIC — trailing process snapshot ============ --}}
    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="px-4 py-3 border-b border-gray-100">
            <h2 class="text-sm font-semibold text-gray-700 uppercase tracking-wide">Trailing 90 days</h2>
        </div>
        <div class="p-4">
            @if ($cockpit->trailing && $cockpit->trailing->sampleSize > 0)
                <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                    <div><div class="text-xs text-gray-400 uppercase">Trades</div><div class="text-lg font-semibold text-gray-900">{{ $cockpit->trailing->sampleSize }}</div></div>
                    <div><div class="text-xs text-gray-400 uppercase">Win rate</div><div class="text-lg font-semibold text-gray-900">{{ $fmtMetric($cockpit->trailing->winRate) }}</div></div>
                    <div><div class="text-xs text-gray-400 uppercase">Expectancy</div><div class="text-lg font-semibold text-gray-900">{{ $fmtMetric($cockpit->trailing->expectancy) }}</div></div>
                    <div><div class="text-xs text-gray-400 uppercase">Avg R</div><div class="text-lg font-semibold text-gray-900">{{ $fmtMetric($cockpit->trailing->averageR) }}</div></div>
                </div>
                <a href="{{ route('calendar') }}" wire:navigate class="inline-block mt-3 text-xs text-indigo-600 hover:underline">Open the calendar &rarr;</a>
            @else
                <p class="text-sm text-gray-400">Not enough data yet (n=0) for a trailing snapshot.</p>
            @endif
        </div>
    </section>

</div>
