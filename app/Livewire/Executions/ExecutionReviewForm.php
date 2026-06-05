<?php

namespace App\Livewire\Executions;

use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Evidence\Repositories\Contracts\EvidenceRepository;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Metrics\Services\ExecutionMetricsCalculator;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Review\Actions\SubmitExecutionReviewAction;
use App\Domain\Review\DTOs\ExecutionReviewData;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use App\Domain\Review\Enums\RepeatSetupAnswer;
use App\Domain\Review\Enums\ReviewEmotion;
use App\Domain\Review\Enums\ReviewMistakeType;
use App\Domain\Review\Enums\ReviewStrengthType;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Phase UX-2: Execution Review form.
 *
 * Only available for closed executions. Hydrates from the latest review
 * version so revising shows the current values rather than a blank form.
 * Each submission creates a new immutable ExecutionReviewVersion via
 * SubmitExecutionReviewAction — previous versions are never mutated.
 */
class ExecutionReviewForm extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $executionId;

    public ?string $followed_plan = null;
    public ?string $would_repeat_setup = null;
    public ?int $confidence_before_trade = null;
    public ?int $confidence_after_trade = null;
    public ?int $execution_quality_score = null;
    public ?int $discipline_score = null;
    public ?string $dominant_emotion = null;
    public ?int $emotion_intensity = null;
    public ?string $biggest_mistake_type = null;
    public ?string $biggest_strength_type = null;
    public ?string $biggest_mistake = null;
    public ?string $biggest_strength = null;
    public ?string $lesson_learned = null;
    public ?string $improvement_intent = null;
    public ?string $freeform_reflection = null;
    public bool $submitted = false;

    /**
     * Per-signal responses keyed by signal_type (BehavioralSignalType enum value):
     *   [signalType => ['trader_response' => 'confirmed|rejected', 'note' => string|null]]
     *
     * Persisted on the version as a list of
     *   [{signal_type, trader_response, note}, ...]
     * matching the convention exercised by ExecutionReviewTest.
     */
    public array $signal_responses = [];

    public function mount(StrategyExecution $execution): void
    {
        $this->authorize('view', $execution);
        abort_unless($execution->status === ExecutionStatus::Closed, 404);

        $this->executionId = $execution->id;

        $version = $execution->executionReview?->currentVersion;
        if ($version !== null) {
            $this->followed_plan           = $version->followed_plan?->value;
            $this->would_repeat_setup      = $version->would_repeat_setup?->value;
            $this->confidence_before_trade = $version->confidence_before_trade;
            $this->confidence_after_trade  = $version->confidence_after_trade;
            $this->execution_quality_score = $version->execution_quality_score;
            $this->discipline_score        = $version->discipline_score;
            $this->dominant_emotion        = $version->dominant_emotion?->value;
            $this->emotion_intensity       = $version->emotion_intensity;
            $this->biggest_mistake_type    = $version->biggest_mistake_type?->value;
            $this->biggest_strength_type   = $version->biggest_strength_type?->value;
            $this->biggest_mistake         = $version->biggest_mistake;
            $this->biggest_strength        = $version->biggest_strength;
            $this->lesson_learned          = $version->lesson_learned;
            $this->improvement_intent      = $version->improvement_intent;
            $this->freeform_reflection     = $version->freeform_reflection;

            foreach ((array) ($version->signal_responses ?? []) as $entry) {
                if (! is_array($entry) || ! isset($entry['signal_type'])) {
                    continue;
                }
                $this->signal_responses[(string) $entry['signal_type']] = [
                    'trader_response' => $entry['trader_response'] ?? null,
                    'note'            => $entry['note']            ?? null,
                ];
            }
        }

        if ($version === null) {
            $execution->load('behavioralSignals');
            foreach ($execution->behavioralSignals as $signal) {
                if (in_array($signal->status, [BehavioralSignalStatus::Rejected, BehavioralSignalStatus::Superseded], true)) {
                    continue;
                }
                if (in_array($signal->severity->value, ['critical', 'high'], true)) {
                    $this->signal_responses[$signal->type->value] ??= ['trader_response' => 'confirmed', 'note' => null];
                }
            }
        }
    }

    protected function rules(): array
    {
        return [
            'followed_plan'           => ['nullable', Rule::enum(PlanAdherenceAnswer::class)],
            'would_repeat_setup'      => ['nullable', Rule::enum(RepeatSetupAnswer::class)],
            'confidence_before_trade' => ['nullable', 'integer', 'between:1,5'],
            'confidence_after_trade'  => ['nullable', 'integer', 'between:1,5'],
            'execution_quality_score' => ['nullable', 'integer', 'between:1,5'],
            'discipline_score'        => ['nullable', 'integer', 'between:1,5'],
            'dominant_emotion'        => ['nullable', Rule::enum(ReviewEmotion::class)],
            'emotion_intensity'       => ['nullable', 'integer', 'between:1,5'],
            'biggest_mistake_type'    => ['nullable', Rule::enum(ReviewMistakeType::class)],
            'biggest_strength_type'   => ['nullable', Rule::enum(ReviewStrengthType::class)],
            'biggest_mistake'         => ['nullable', 'string', 'max:5000'],
            'biggest_strength'        => ['nullable', 'string', 'max:5000'],
            'lesson_learned'          => ['nullable', 'string', 'max:5000'],
            'improvement_intent'      => ['nullable', 'string', 'max:5000'],
            'freeform_reflection'     => ['nullable', 'string', 'max:5000'],

            'signal_responses'                    => ['array'],
            'signal_responses.*.trader_response'  => ['nullable', Rule::in(['confirmed', 'rejected'])],
            'signal_responses.*.note'             => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Toggle an enum-backed chip. Click the same value twice to clear it.
     * Used instead of inline $set() because $set('field', '') would store an
     * empty string that the Rule::enum validator rejects on submit.
     */
    public function toggleField(string $field, string $value): void
    {
        $allowed = [
            'followed_plan',
            'would_repeat_setup',
            'dominant_emotion',
            'biggest_mistake_type',
            'biggest_strength_type',
        ];

        if (! in_array($field, $allowed, true)) {
            return;
        }

        $this->{$field} = $this->{$field} === $value ? null : $value;
    }

    public function setSignalResponse(string $signalType, string $response): void
    {
        if (! in_array($response, ['confirmed', 'rejected'], true)) {
            return;
        }

        $current = $this->signal_responses[$signalType] ?? ['trader_response' => null, 'note' => null];
        $current['trader_response'] = $current['trader_response'] === $response ? null : $response;
        $this->signal_responses[$signalType] = $current;
    }

    public function submit(
        SubmitExecutionReviewAction $action,
        StrategyExecutionRepository $repo,
    ): void {
        $validated = $this->validate();

        $execution = $repo->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);
        $this->authorize('view', $execution);
        abort_unless($execution->status === ExecutionStatus::Closed, 404);

        $action($execution, new ExecutionReviewData(
            journalEntryId:        $execution->journalEntry?->id,
            followedPlan:          $validated['followed_plan']      ? PlanAdherenceAnswer::from($validated['followed_plan']) : null,
            wouldRepeatSetup:      $validated['would_repeat_setup'] ? RepeatSetupAnswer::from($validated['would_repeat_setup']) : null,
            confidenceBeforeTrade: $validated['confidence_before_trade'],
            confidenceAfterTrade:  $validated['confidence_after_trade'],
            executionQualityScore: $validated['execution_quality_score'],
            disciplineScore:       $validated['discipline_score'],
            dominantEmotion:       $validated['dominant_emotion']      ? ReviewEmotion::from($validated['dominant_emotion']) : null,
            emotionIntensity:      $validated['emotion_intensity'],
            biggestMistakeType:    $validated['biggest_mistake_type']  ? ReviewMistakeType::from($validated['biggest_mistake_type']) : null,
            biggestStrengthType:   $validated['biggest_strength_type'] ? ReviewStrengthType::from($validated['biggest_strength_type']) : null,
            signalResponses:       $this->toSignalResponseList($validated['signal_responses'] ?? []),
            biggestMistake:        $validated['biggest_mistake']      ?: null,
            biggestStrength:       $validated['biggest_strength']     ?: null,
            lessonLearned:         $validated['lesson_learned']       ?: null,
            improvementIntent:     $validated['improvement_intent']   ?: null,
            freeformReflection:    $validated['freeform_reflection']  ?: null,
        ));

        $this->submitted = true;
    }

    public function render(
        StrategyExecutionRepository $repo,
        ExecutionMetricsCalculator $metricsCalculator,
        EvidenceRepository $evidenceRepo,
    ) {
        $execution = $repo->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);

        $execution->load([
            'legs',
            'strategyVersion.strategy',
            'executionReview.versions',
            'behavioralSignals',
        ]);

        $metrics = $metricsCalculator->calculateFromLegs($execution->legs, $execution->direction);

        $signals = $execution->behavioralSignals
            ->reject(fn (BehavioralSignal $s) => in_array(
                $s->status,
                [BehavioralSignalStatus::Rejected, BehavioralSignalStatus::Superseded],
                true,
            ))
            ->sortByDesc(fn (BehavioralSignal $s) => $s->detected_at?->getTimestamp() ?? 0)
            ->values();

        $review  = $execution->executionReview;
        $history = $review?->versions->sortByDesc('version_number')->values() ?? collect();
        $evidence = $evidenceRepo->forExecution($execution->id, auth()->id());

        return view('livewire.executions.execution-review-form', [
            'execution'      => $execution,
            'metrics'        => $metrics,
            'signals'        => $signals,
            'evidence'       => $evidence,
            'review'         => $review,
            'history'        => $history,
            'isRevision'     => $review !== null && $review->status !== ExecutionReviewStatus::Draft,
            'planAdherence'  => PlanAdherenceAnswer::cases(),
            'repeatAnswers'  => RepeatSetupAnswer::cases(),
            'emotions'       => ReviewEmotion::cases(),
            'mistakeTypes'   => ReviewMistakeType::cases(),
            'strengthTypes'  => ReviewStrengthType::cases(),
        ]);
    }

    /**
     * Reshape the keyed signal_responses array into the list form expected by
     * SubmitExecutionReviewAction::validate() and stored on the version row.
     *
     * @param  array<string, array{trader_response: ?string, note: ?string}>  $responses
     * @return list<array{signal_type: string, trader_response: string, note: ?string}>|null
     */
    private function toSignalResponseList(array $responses): ?array
    {
        $list = [];
        foreach ($responses as $signalType => $entry) {
            $response = $entry['trader_response'] ?? null;
            if ($response === null) {
                continue;
            }
            $list[] = [
                'signal_type'     => (string) $signalType,
                'trader_response' => (string) $response,
                'note'            => isset($entry['note']) && $entry['note'] !== '' ? (string) $entry['note'] : null,
            ];
        }

        return $list === [] ? null : $list;
    }
}
