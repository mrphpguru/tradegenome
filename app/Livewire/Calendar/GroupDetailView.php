<?php

namespace App\Livewire\Calendar;

use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Journal\Models\JournalEntry;
use Carbon\CarbonImmutable;
use Livewire\Component;

/**
 * Phase CAL-1A v2: full trade-idea detail view, lives inside the
 * day panel. Reached via DayDetailPanel::openCard().
 *
 * For grouped trades, renders the entire ExecutionGroup — every
 * leg across all days, not just the day's slice. The trade idea
 * is the unit of memory here; the calendar provides temporal entry.
 *
 * For standalone trades, renders the single StrategyExecution with
 * its TradeLegs, review, signals, journal entries, and evidence.
 */
class GroupDetailView extends Component
{
    public string $cardKey = '';
    public string $date = '';
    public ?int $expandedLegId = null;

    public function mount(string $cardKey, string $date): void
    {
        $this->cardKey = $cardKey;
        $this->date = $date;
    }

    public function toggleLeg(int $executionId): void
    {
        $this->expandedLegId = $this->expandedLegId === $executionId ? null : $executionId;
    }

    public function render()
    {
        $timezone = auth()->user()->timezone ?? config('app.timezone', 'UTC');
        [$kind, $idStr] = explode(':', $this->cardKey, 2) + ['', ''];
        $id = (int) $idStr;

        $isGroup = $kind === 'g';
        $group = null;
        $executions = collect();

        if ($isGroup) {
            $group = ExecutionGroup::query()
                ->where('user_id', auth()->id())
                ->where('id', $id)
                ->first();

            if ($group !== null) {
                $executions = StrategyExecution::query()
                    ->with([
                        'legs',
                        'strategyVersion.strategy',
                        'behavioralSignals',
                        'executionReview.currentVersion',
                        'evidence',
                        'journalEntry',
                    ])
                    ->where('user_id', auth()->id())
                    ->where('execution_group_id', $group->id)
                    ->orderBy('opened_at')
                    ->orderBy('id')
                    ->get();
            }
        } else {
            $executions = StrategyExecution::query()
                ->with([
                    'legs',
                    'strategyVersion.strategy',
                    'behavioralSignals',
                    'executionReview.currentVersion',
                    'evidence',
                    'journalEntry',
                ])
                ->where('user_id', auth()->id())
                ->where('id', $id)
                ->get();
        }

        if ($executions->isEmpty()) {
            return view('livewire.calendar.group-detail-view', [
                'notFound'        => true,
                'dateLabel'       => CarbonImmutable::parse($this->date, $timezone)->format('l, M j'),
                'timezone'        => $timezone,
                'label'           => 'Trade not found',
                'isGroup'         => $isGroup,
                'executions'      => collect(),
                'timelineEvents'  => [],
                'totalPnl'        => 0.0,
                'avgR'            => null,
                'rangeOpened'     => null,
                'rangeClosed'     => null,
                'unreviewedCount' => 0,
                'signals'         => collect(),
                'journals'        => collect(),
                'evidence'        => collect(),
                'workspaceHref'   => null,
                'workspaceLabel'  => null,
            ]);
        }

        $totalPnl = (float) $executions->sum(fn (StrategyExecution $e) => (float) $e->realized_pnl);
        $rValues = $executions
            ->filter(fn (StrategyExecution $e) => $e->realized_r !== null)
            ->map(fn (StrategyExecution $e) => (float) $e->realized_r);
        $avgR = $rValues->isEmpty() ? null : $rValues->average();
        $rangeOpened = $executions
            ->map(fn (StrategyExecution $e) => $e->opened_at ? CarbonImmutable::parse($e->opened_at, 'UTC') : null)
            ->filter()
            ->sort()
            ->first();
        $rangeClosed = $executions
            ->map(fn (StrategyExecution $e) => $e->closed_at ? CarbonImmutable::parse($e->closed_at, 'UTC') : null)
            ->filter()
            ->sortDesc()
            ->first();

        $unreviewedCount = $executions->filter(fn (StrategyExecution $e) =>
            $e->executionReview === null || $e->executionReview->current_version_id === null
        )->count();

        // Flat chronological timeline of TradeLeg events across all legs.
        $timelineEvents = $executions->flatMap(function (StrategyExecution $e) {
            return $e->legs->map(fn ($leg) => [
                'execution' => $e,
                'leg'       => $leg,
                'when'      => CarbonImmutable::parse($leg->executed_at, 'UTC'),
            ]);
        })
            ->sortBy('when')
            ->values()
            ->all();

        // Rolled-up behavioral signals across all legs.
        $signals = $executions->flatMap(fn (StrategyExecution $e) => $e->behavioralSignals);

        // Journal entries — on the group itself + on any leg.
        $journalsOnGroup = ($isGroup && $group !== null)
            ? JournalEntry::query()->where('execution_group_id', $group->id)->get()
            : collect();
        $journalsOnLegs = $executions->map(fn (StrategyExecution $e) => $e->journalEntry)->filter();
        $journals = $journalsOnGroup->merge($journalsOnLegs)->unique('id');

        // Evidence — across all legs.
        $evidence = $executions->flatMap(fn (StrategyExecution $e) => $e->evidence);

        $label = $isGroup
            ? ($group->label ?? 'Trade #'.$group->id)
            : trim(($executions->first()->symbol ?? 'Trade').' '.($executions->first()->direction?->value ?? ''));

        $workspaceHref = $isGroup
            ? route('groups.show', ['group' => $group->id])
            : route('executions.show', ['execution' => $executions->first()->id]);
        $workspaceLabel = $isGroup ? 'Open trade in workspace →' : 'Open execution in workspace →';

        return view('livewire.calendar.group-detail-view', [
            'notFound'        => false,
            'dateLabel'       => CarbonImmutable::parse($this->date, $timezone)->format('l, M j'),
            'timezone'        => $timezone,
            'label'           => $label,
            'isGroup'         => $isGroup,
            'executions'      => $executions,
            'timelineEvents'  => $timelineEvents,
            'totalPnl'        => $totalPnl,
            'avgR'            => $avgR,
            'rangeOpened'     => $rangeOpened,
            'rangeClosed'     => $rangeClosed,
            'unreviewedCount' => $unreviewedCount,
            'signals'         => $signals,
            'journals'        => $journals,
            'evidence'        => $evidence,
            'workspaceHref'   => $workspaceHref,
            'workspaceLabel'  => $workspaceLabel,
        ]);
    }
}
