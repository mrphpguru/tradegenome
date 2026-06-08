<?php

namespace App\Domain\Execution\Queries;

use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\DTOs\ReplayPlanComparison;
use App\Domain\Execution\DTOs\ReplayReflection;
use App\Domain\Execution\DTOs\ReplayTimelineEvent;
use App\Domain\Execution\DTOs\ReplayTradePlanComparison;
use App\Domain\Execution\DTOs\ReplayWorkspace;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class ReplayWorkspaceForTrade
{
    public function run(string $cardKey, string $date, int $userId, string $timezone): ReplayWorkspace
    {
        [$kind, $id] = $this->parseCardKey($cardKey);
        $dateLabel = CarbonImmutable::parse($date, $timezone)->format('l, M j');
        $isGroup = $kind === 'g';

        $group = null;
        $executions = collect();

        if ($isGroup) {
            $group = ExecutionGroup::query()
                ->with('strategyVersion.strategy')
                ->where('user_id', $userId)
                ->where('id', $id)
                ->first();

            if ($group !== null) {
                $executions = StrategyExecution::query()
                    ->with($this->executionRelations())
                    ->where('user_id', $userId)
                    ->where('execution_group_id', $group->id)
                    ->orderBy('opened_at')
                    ->orderBy('id')
                    ->get();
            }
        } elseif ($kind === 'e') {
            $executions = StrategyExecution::query()
                ->with($this->executionRelations())
                ->where('user_id', $userId)
                ->where('id', $id)
                ->get();
        }

        if ($executions->isEmpty()) {
            return new ReplayWorkspace(
                cardKey: $cardKey,
                date: $date,
                dateLabel: $dateLabel,
                timezone: $timezone,
                isGroup: $isGroup,
                notFound: true,
                label: 'Trade not found',
                strategyLabel: null,
                versionLabel: null,
                marketLabel: null,
                environmentLabel: null,
                statusLabel: null,
                legCount: 0,
                openedAt: null,
                closedAt: null,
                totalPnl: 0.0,
                averageR: null,
                reviewedLegCount: 0,
                unreviewedLegCount: 0,
                latestLesson: null,
                journalPreview: null,
                workspaceHref: null,
                workspaceLabel: null,
                executions: collect(),
                timelineEvents: collect(),
                signals: collect(),
                journals: collect(),
                evidence: collect(),
            );
        }

        /** @var StrategyExecution $first */
        $first = $executions->first();
        $strategyVersion = $group?->strategyVersion ?? $first->strategyVersion;
        $rValues = $executions
            ->filter(fn (StrategyExecution $execution) => $execution->realized_r !== null)
            ->map(fn (StrategyExecution $execution) => (float) $execution->realized_r);
        $journals = $this->journals($isGroup, $group, $executions);
        $evidence = $executions->flatMap(fn (StrategyExecution $execution) => $execution->evidence)->values();
        $signals = $executions->flatMap(fn (StrategyExecution $execution) => $execution->behavioralSignals)->values();
        $reviewedLegCount = $executions->filter(fn (StrategyExecution $execution) => $this->hasSubmittedReview($execution))->count();

        return new ReplayWorkspace(
            cardKey: $cardKey,
            date: $date,
            dateLabel: $dateLabel,
            timezone: $timezone,
            isGroup: $isGroup,
            notFound: false,
            label: $this->label($isGroup, $group, $first),
            strategyLabel: $strategyVersion?->strategy?->name,
            versionLabel: $strategyVersion ? 'v'.$strategyVersion->version_number : null,
            marketLabel: $first->market?->value,
            environmentLabel: $first->execution_environment?->value,
            statusLabel: $this->statusLabel($executions),
            legCount: $executions->count(),
            openedAt: $this->rangeDate($executions, 'opened_at', 'asc'),
            closedAt: $this->rangeDate($executions, 'closed_at', 'desc'),
            totalPnl: (float) $executions->sum(fn (StrategyExecution $execution) => (float) $execution->realized_pnl),
            averageR: $rValues->isEmpty() ? null : (float) $rValues->average(),
            reviewedLegCount: $reviewedLegCount,
            unreviewedLegCount: $executions->count() - $reviewedLegCount,
            latestLesson: $this->latestLesson($executions),
            journalPreview: $this->journalPreview($journals),
            workspaceHref: $isGroup && $group !== null
                ? route('groups.show', ['group' => $group->id])
                : route('executions.show', ['execution' => $first->id]),
            workspaceLabel: $isGroup ? 'Open trade in workspace ->' : 'Open execution in workspace ->',
            executions: $executions,
            timelineEvents: $this->timelineEvents($executions, $journals, $evidence, $signals),
            signals: $signals,
            journals: $journals,
            evidence: $evidence,
            reflection: $this->reflection($executions, $journals, $reviewedLegCount),
            planComparisons: $this->planComparisons($executions),
            tradePlanComparison: $this->tradePlanComparison($executions),
        );
    }

    /**
     * @return array<int, string>
     */
    private function executionRelations(): array
    {
        return [
            'legs',
            'strategyVersion.strategy',
            'behavioralSignals',
            'executionReview.currentVersion',
            'evidence',
            'journalEntry',
            'tradePlan.scenarios',
            'tradePlan.dailyPreparation',
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function parseCardKey(string $cardKey): array
    {
        [$kind, $id] = explode(':', $cardKey, 2) + ['', '0'];

        return [$kind, (int) $id];
    }

    private function label(bool $isGroup, ?ExecutionGroup $group, StrategyExecution $execution): string
    {
        if ($isGroup) {
            return $group?->label ?? 'Trade #'.$group?->id;
        }

        return trim(($execution->symbol ?? 'Trade').' '.($execution->direction?->value ?? ''));
    }

    /**
     * @param Collection<int, StrategyExecution> $executions
     */
    private function statusLabel(Collection $executions): ?string
    {
        return $executions
            ->map(fn (StrategyExecution $execution) => $execution->status?->value)
            ->filter()
            ->unique()
            ->count() === 1
            ? $executions->first()?->status?->value
            : 'mixed';
    }

    /**
     * @param Collection<int, StrategyExecution> $executions
     */
    private function rangeDate(Collection $executions, string $field, string $direction): ?CarbonImmutable
    {
        $dates = $executions
            ->map(fn (StrategyExecution $execution) => $execution->{$field} ? CarbonImmutable::parse($execution->{$field}, 'UTC') : null)
            ->filter()
            ->sort();

        if ($dates->isEmpty()) {
            return null;
        }

        return $direction === 'desc' ? $dates->last() : $dates->first();
    }

    private function hasSubmittedReview(StrategyExecution $execution): bool
    {
        return $execution->executionReview !== null
            && $execution->executionReview->current_version_id !== null;
    }

    /**
     * @param Collection<int, StrategyExecution> $executions
     * @return Collection<int, JournalEntry>
     */
    private function journals(bool $isGroup, ?ExecutionGroup $group, Collection $executions): Collection
    {
        $journalsOnGroup = ($isGroup && $group !== null)
            ? JournalEntry::query()->where('execution_group_id', $group->id)->orderBy('created_at')->get()
            : collect();
        $journalsOnLegs = $executions->map(fn (StrategyExecution $execution) => $execution->journalEntry)->filter();

        return $journalsOnGroup->merge($journalsOnLegs)->unique('id')->values();
    }

    /**
     * @param Collection<int, StrategyExecution> $executions
     */
    private function latestLesson(Collection $executions): ?string
    {
        return $executions
            ->map(fn (StrategyExecution $execution) => $execution->executionReview?->currentVersion)
            ->filter()
            ->sortByDesc(fn ($version) => $version->submitted_at?->getTimestamp() ?? 0)
            ->map(fn ($version) => trim((string) $version->lesson_learned))
            ->first(fn (string $lesson) => $lesson !== '');
    }

    /**
     * @param Collection<int, JournalEntry> $journals
     */
    private function journalPreview(Collection $journals): ?string
    {
        return $journals
            ->sortByDesc(fn (JournalEntry $entry) => $entry->created_at?->getTimestamp() ?? 0)
            ->map(fn (JournalEntry $entry) => trim((string) ($entry->execution_notes ?? $entry->lessons ?? '')))
            ->first(fn (string $preview) => $preview !== '');
    }

    /**
     * @param Collection<int, StrategyExecution> $executions
     * @param Collection<int, JournalEntry> $journals
     */
    private function reflection(Collection $executions, Collection $journals, int $reviewedLegCount): ReplayReflection
    {
        $versions = $this->submittedVersions($executions);
        $latestVersion = $versions->first();

        $mistakes = $versions
            ->map(fn (ExecutionReviewVersion $version) => $version->biggest_mistake_type)
            ->filter(fn ($mistake) => $mistake !== null && $mistake->value !== 'none')
            ->map(fn ($mistake) => $this->enumLabel($mistake->value))
            ->unique()
            ->values();

        $strengths = $versions
            ->map(fn (ExecutionReviewVersion $version) => $version->biggest_strength_type)
            ->filter()
            ->map(fn ($strength) => $this->enumLabel($strength->value))
            ->unique()
            ->values();

        $journalPreviews = $journals
            ->sortBy(fn (JournalEntry $entry) => $entry->created_at?->getTimestamp() ?? 0)
            ->map(fn (JournalEntry $entry) => trim((string) ($entry->execution_notes ?? $entry->lessons ?? '')))
            ->filter(fn (string $preview) => $preview !== '')
            ->map(fn (string $preview) => Str::limit($preview, 160))
            ->values();

        return new ReplayReflection(
            reviewedLegCount: $reviewedLegCount,
            unreviewedLegCount: $executions->count() - $reviewedLegCount,
            latestLesson: $this->latestLesson($executions),
            dominantEmotionLabel: $latestVersion?->dominant_emotion?->value
                ? $this->enumLabel($latestVersion->dominant_emotion->value)
                : null,
            followedPlanLabel: $this->followedPlanRollup($versions),
            mistakeLabels: $mistakes,
            strengthLabels: $strengths,
            journalPreviews: $journalPreviews,
        );
    }

    /**
     * @param Collection<int, StrategyExecution> $executions
     * @return Collection<int, ExecutionReviewVersion>
     */
    private function submittedVersions(Collection $executions): Collection
    {
        return $executions
            ->map(fn (StrategyExecution $execution) => $execution->executionReview?->currentVersion)
            ->filter()
            ->sortByDesc(fn (ExecutionReviewVersion $version) => $version->submitted_at?->getTimestamp() ?? 0)
            ->values();
    }

    /**
     * @param Collection<int, ExecutionReviewVersion> $versions
     */
    private function followedPlanRollup(Collection $versions): ?string
    {
        $answers = $versions
            ->map(fn (ExecutionReviewVersion $version) => $version->followed_plan?->value)
            ->filter()
            ->unique()
            ->values();

        if ($answers->isEmpty()) {
            return null;
        }

        return $answers->count() === 1
            ? $this->enumLabel($answers->first())
            : 'Mixed across legs';
    }

    /**
     * @param Collection<int, StrategyExecution> $executions
     * @return Collection<int, ReplayPlanComparison>
     */
    private function planComparisons(Collection $executions): Collection
    {
        return $executions
            ->map(function (StrategyExecution $execution) {
                $version = $execution->executionReview?->currentVersion;
                $openingLegs = $execution->legs->filter(
                    fn (TradeLeg $leg) => $leg->kind?->isOpening() ?? false,
                );

                return new ReplayPlanComparison(
                    executionId: $execution->id,
                    symbol: (string) ($execution->symbol ?? 'Trade'),
                    plannedEntry: $this->fmt($execution->planned_entry),
                    plannedStop: $this->fmt($execution->planned_stop),
                    plannedTarget: $this->fmt($execution->planned_target),
                    plannedQuantity: $this->fmt($execution->planned_quantity, 0),
                    actualEntry: $this->weightedEntry($openingLegs),
                    actualQuantity: $openingLegs->isEmpty()
                        ? null
                        : $this->fmt((string) $openingLegs->sum(fn (TradeLeg $leg) => (float) $leg->quantity), 0),
                    realizedPnl: $this->fmt($execution->realized_pnl),
                    followedPlanLabel: $version?->followed_plan?->value
                        ? $this->enumLabel($version->followed_plan->value)
                        : null,
                    mistakeLabel: ($version?->biggest_mistake_type !== null && $version?->biggest_mistake_type?->value !== 'none')
                        ? $this->enumLabel($version->biggest_mistake_type->value)
                        : null,
                );
            })
            ->filter(fn (ReplayPlanComparison $comparison) => $comparison->hasAnything())
            ->values();
    }

    /**
     * The morning Preparation plan this trade idea was taken against, beside
     * its realized outcome. Null when no execution in the replay is linked to
     * a plan. The "scenario you traded" is the priced scenario whose entry is
     * closest to your actual fill (falling back to the bias-matching one).
     *
     * @param Collection<int, StrategyExecution> $executions
     */
    private function tradePlanComparison(Collection $executions): ?ReplayTradePlanComparison
    {
        $plan = $executions
            ->map(fn (StrategyExecution $execution) => $execution->tradePlan)
            ->filter()
            ->first();

        if ($plan === null) {
            return null;
        }

        $openingLegs = $executions->flatMap(
            fn (StrategyExecution $execution) => $execution->legs->filter(
                fn (TradeLeg $leg) => $leg->kind?->isOpening() ?? false,
            ),
        );
        $actualEntry = $this->weightedEntry($openingLegs);

        $scenario = $this->chosenScenario($plan, $actualEntry);

        $rValues = $executions
            ->filter(fn (StrategyExecution $execution) => $execution->realized_r !== null)
            ->map(fn (StrategyExecution $execution) => (float) $execution->realized_r);

        return new ReplayTradePlanComparison(
            tradePlanId:       $plan->id,
            symbol:            (string) $plan->symbol,
            prepDateLabel:     $plan->dailyPreparation?->prep_date?->format('M j'),
            biasLabel:         $plan->bias?->label(),
            conviction:        $plan->conviction,
            scenarioTypeLabel: $scenario?->type?->label(),
            plannedEntry:      $this->fmt($scenario?->entry),
            plannedStop:       $this->fmt($scenario?->stop),
            plannedTarget:     $this->fmt($scenario?->target),
            plannedRiskReward: $scenario?->riskReward(),
            actualEntry:       $actualEntry,
            realizedPnl:       $this->fmt($executions->sum(fn (StrategyExecution $execution) => (float) $execution->realized_pnl)),
            realizedR:         $rValues->isEmpty() ? null : $this->fmt((string) $rValues->average()),
            followedPlanLabel: $this->followedPlanRollup($this->submittedVersions($executions)),
        );
    }

    /**
     * Pick the priced scenario the trader actually traded: closest entry to
     * the realized fill, else the one matching the plan's bias, else the first.
     */
    private function chosenScenario(mixed $plan, ?string $actualEntry): mixed
    {
        $priced = $plan->scenarios->filter(fn ($scenario) => $scenario->entry !== null);

        if ($priced->isEmpty()) {
            return null;
        }

        if ($actualEntry !== null) {
            $target = (float) str_replace(',', '', $actualEntry);

            return $priced
                ->sortBy(fn ($scenario) => abs((float) $scenario->entry - $target))
                ->first();
        }

        return $priced->first(fn ($scenario) => $scenario->type?->value === $plan->bias?->value)
            ?? $priced->first();
    }

    /**
     * @param Collection<int, TradeLeg> $openingLegs
     */
    private function weightedEntry(Collection $openingLegs): ?string
    {
        $quantity = (float) $openingLegs->sum(fn (TradeLeg $leg) => (float) $leg->quantity);

        if ($quantity <= 0.0) {
            return null;
        }

        $notional = (float) $openingLegs->sum(fn (TradeLeg $leg) => (float) $leg->quantity * (float) $leg->price);

        return $this->fmt((string) ($notional / $quantity));
    }

    private function fmt(int|float|string|null $value, int $decimals = 2): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format((float) $value, $decimals);
    }

    private function enumLabel(string $value): string
    {
        return Str::headline($value);
    }

    /**
     * @param Collection<int, StrategyExecution> $executions
     * @param Collection<int, JournalEntry> $journals
     * @param Collection<int, ExecutionEvidence> $evidence
     * @param Collection<int, BehavioralSignal> $signals
     * @return Collection<int, ReplayTimelineEvent>
     */
    private function timelineEvents(Collection $executions, Collection $journals, Collection $evidence, Collection $signals): Collection
    {
        $events = collect();

        foreach ($executions as $execution) {
            foreach ($execution->legs as $leg) {
                $events->push($this->fillEvent($execution, $leg));
            }

            $review = $execution->executionReview;
            if ($review !== null && $review->currentVersion !== null) {
                $events->push($this->reviewEvent($execution, $review));
            }
        }

        foreach ($evidence as $item) {
            $events->push($this->evidenceEvent($item));
        }

        foreach ($signals as $signal) {
            $events->push($this->signalEvent($signal));
        }

        foreach ($journals as $journal) {
            $events->push($this->journalEvent($journal));
        }

        return $events
            ->sortBy(fn (ReplayTimelineEvent $event) => [
                $event->occurredAt?->getTimestamp() ?? PHP_INT_MAX,
                $this->eventPriority($event->type),
                $event->legId ?? $event->evidenceId ?? $event->signalId ?? $event->journalId ?? $event->reviewId ?? 0,
            ])
            ->values();
    }

    private function fillEvent(StrategyExecution $execution, TradeLeg $leg): ReplayTimelineEvent
    {
        $kind = $leg->kind?->value ?? 'fill';
        $side = $leg->side?->value ?? '';

        return new ReplayTimelineEvent(
            type: $this->fillEventType($kind),
            occurredAt: $leg->executed_at ? CarbonImmutable::parse($leg->executed_at, 'UTC') : null,
            label: trim($side.' '.$kind),
            summary: $execution->symbol,
            symbol: $execution->symbol,
            executionId: $execution->id,
            legId: $leg->id,
            category: $kind,
            tone: $side === 'buy' ? 'positive' : ($side === 'sell' ? 'negative' : 'neutral'),
            quantity: (string) $leg->quantity,
            price: (string) $leg->price,
        );
    }

    private function fillEventType(string $kind): string
    {
        return match ($kind) {
            'entry' => 'entry',
            'scale_in' => 'scale_in',
            'hedge' => 'hedge',
            'partial_exit' => 'partial_exit',
            'stop' => 'stop',
            'target' => 'target',
            'exit' => 'exit',
            default => 'fill',
        };
    }

    private function evidenceEvent(ExecutionEvidence $evidence): ReplayTimelineEvent
    {
        return new ReplayTimelineEvent(
            type: 'evidence',
            occurredAt: $evidence->captured_at ? CarbonImmutable::parse($evidence->captured_at, 'UTC') : null,
            label: $evidence->category?->label() ?? 'Evidence',
            summary: $evidence->caption ?: $evidence->original_name,
            detail: $evidence->original_name,
            executionId: $evidence->strategy_execution_id,
            legId: $evidence->trade_leg_id,
            evidenceId: $evidence->id,
            category: $evidence->category?->value,
            tone: 'evidence',
            isExpandable: $evidence->isImage(),
        );
    }

    private function signalEvent(BehavioralSignal $signal): ReplayTimelineEvent
    {
        return new ReplayTimelineEvent(
            type: 'signal',
            occurredAt: $signal->detected_at ? CarbonImmutable::parse($signal->detected_at, 'UTC') : null,
            label: Str::headline($signal->type?->value ?? 'Signal'),
            summary: $signal->category ? Str::headline($signal->category->value) : null,
            executionId: $signal->strategy_execution_id,
            signalId: $signal->id,
            category: $signal->tier?->value,
            tone: 'signal',
        );
    }

    private function journalEvent(JournalEntry $journal): ReplayTimelineEvent
    {
        return new ReplayTimelineEvent(
            type: 'journal',
            occurredAt: $journal->created_at ? CarbonImmutable::parse($journal->created_at, 'UTC') : null,
            label: 'Journal',
            summary: Str::limit(trim((string) ($journal->execution_notes ?? $journal->lessons ?? '')), 140),
            executionId: $journal->strategy_execution_id,
            journalId: $journal->id,
            tone: 'reflection',
        );
    }

    private function reviewEvent(StrategyExecution $execution, ExecutionReview $review): ReplayTimelineEvent
    {
        $version = $review->currentVersion;

        return new ReplayTimelineEvent(
            type: $review->status?->value === 'revised' ? 'review_revised' : 'review_submitted',
            occurredAt: $version?->submitted_at ? CarbonImmutable::parse($version->submitted_at, 'UTC') : null,
            label: 'Review',
            summary: $version?->lesson_learned ? Str::limit($version->lesson_learned, 140) : $review->status?->value,
            executionId: $execution->id,
            reviewId: $review->id,
            tone: 'reflection',
        );
    }

    private function eventPriority(string $type): int
    {
        return match ($type) {
            'planned' => 10,
            'entry', 'scale_in', 'hedge', 'partial_exit', 'exit', 'stop', 'target', 'fill' => 20,
            'evidence' => 30,
            'signal' => 40,
            'journal' => 50,
            'review_submitted', 'review_revised' => 60,
            'insight_context' => 70,
            default => 99,
        };
    }
}
