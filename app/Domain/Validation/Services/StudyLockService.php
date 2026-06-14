<?php

namespace App\Domain\Validation\Services;

use App\Domain\Validation\DTOs\CapitalPlan;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\StrategyThesisData;
use App\Domain\Validation\DTOs\ThesisExpectations;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyDraft;
use App\Domain\Validation\Models\StrategyThesis;
use App\Domain\Validation\Strategy\DraftRulesetTransformer;
use App\Domain\Validation\Strategy\StrategyExpressibility;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The Lock gate (Phase 2). A draft can only become a real strategy when it is expressible AND
 * the complete pre-registration — anchored by the Pillar 3 Law (why / where / when-fails /
 * how-much) — is present. On lock it atomically creates a StrategyDefinition (the ruleset) and
 * a locked StrategyThesis (the spine), then deletes the draft. The single creation chokepoint.
 */
final class StudyLockService
{
    public function __construct(
        private readonly DraftRulesetTransformer $transformer,
        private readonly StrategyExpressibility $expressibility,
    ) {}

    /**
     * Every reason this draft cannot be locked, each tied to the wizard step + field that
     * fixes it (so the UI can make them clickable). Empty = lockable.
     *
     * @return array<int,array{message:string,step:int,field:string}>
     */
    public function lockBlockers(StrategyDraft $draft): array
    {
        $b = [];

        if (blank($draft->intent)) {
            $b[] = $this->blocker('Pick your intent (why you are running this study).', 0, 'intent');
        }
        if (blank($draft->name)) {
            $b[] = $this->blocker('Give the study a name.', 1, 'name');
        }
        if (blank($draft->instrument) || blank($draft->timeframe)) {
            $b[] = $this->blocker('Choose an instrument and timeframe.', 2, 'scope');
        }
        if ($draft->direction === 'both') {
            $b[] = $this->blocker('DSL Gap — the engine runs one direction; pick Long or Short.', 2, 'direction');
        }

        // Pillar 3 Law — the four that make a strategy "complete".
        if (blank($draft->edge_thesis)) {
            $b[] = $this->blocker('Law: state WHY it should work (edge thesis).', 3, 'edge');
        }
        if (blank($draft->frequency_expectation)) {
            $b[] = $this->blocker('Set the expected trade frequency.', 3, 'frequency');
        }
        if (blank($draft->holding_expectation)) {
            $b[] = $this->blocker('Set the expected holding period.', 3, 'holding');
        }
        if (empty($draft->regime_works)) {
            $b[] = $this->blocker('Law: state WHERE it should work (at least one regime).', 3, 'regime');
        }
        if (! $this->hasFailureCriterion($draft)) {
            $b[] = $this->blocker('Law: state WHEN it fails (at least one kill-switch).', 4, 'failure');
        }
        if (blank($draft->capital_plan['mode'] ?? null)) {
            $b[] = $this->blocker('Law: state HOW MUCH capital it deserves.', 4, 'capital');
        }
        if ($draft->confidence === null) {
            $b[] = $this->blocker('Set your confidence before testing.', 4, 'confidence');
        }

        // Rules must exist and be expressible.
        $entry = $draft->rules['entry']['conditions'] ?? [];
        if ($this->countValid($entry) === 0) {
            $b[] = $this->blocker('Add at least one entry condition.', 5, 'rules');
        } else {
            $result = $this->expressibility->check($this->engineRuleset($draft));
            if (! $result->ok) {
                $b[] = $this->blocker('DSL Gap — '.$result->reason.' — cannot validate yet.', 5, 'rules');
            }
        }

        if (blank($draft->predicted_failure)) {
            $b[] = $this->blocker('Predict what you would blame if it fails (the fingerprint).', 7, 'predicted');
        }

        return $b;
    }

    private function blocker(string $message, int $step, string $field): array
    {
        return ['message' => $message, 'step' => $step, 'field' => $field];
    }

    public function canLock(StrategyDraft $draft): bool
    {
        return $this->lockBlockers($draft) === [];
    }

    /** Atomically create the strategy + locked thesis and discard the draft. */
    public function lock(StrategyDraft $draft, User $user): StrategyDefinition
    {
        $blockers = $this->lockBlockers($draft);
        if ($blockers !== []) {
            throw new RuntimeException('Study is not ready to lock: '.implode(' ', array_column($blockers, 'message')));
        }

        return DB::transaction(function () use ($draft, $user) {
            $strategy = StrategyDefinition::create([
                'created_by' => $user->id,
                'name' => $draft->name,
                'instrument_scope' => [strtoupper((string) $draft->instrument)],
                'timeframe' => $draft->timeframe,
                'style' => Style::tryFrom((string) $draft->style) ?? Style::Intraday,
                'ruleset' => $this->engineRuleset($draft),
                'position_plan' => $draft->position_plan,
                'status' => StrategyStatus::Encoded,
                'source_url' => $draft->source_url,
                'metadata_json' => $this->metadata($draft),
            ]);

            StrategyThesis::record($strategy, $user, $this->thesisData($draft));

            $draft->delete();

            return $strategy;
        });
    }

    private function engineRuleset(StrategyDraft $draft): array
    {
        return $this->transformer->toEngineRuleset($draft->rules ?? [], (string) $draft->direction);
    }

    private function metadata(StrategyDraft $draft): array
    {
        $meta = [];
        if ($draft->claim_win_min !== null || $draft->claim_win_max !== null) {
            $meta['claim'] = [
                'min' => $draft->claim_win_min,
                'max' => $draft->claim_win_max,
                'metric' => 'win_rate',
            ];
        } elseif (! blank($draft->claimed_edge)) {
            $meta['claim'] = $draft->claimed_edge;
        }

        return $meta;
    }

    private function thesisData(StrategyDraft $draft): StrategyThesisData
    {
        return new StrategyThesisData(
            intent: ThesisIntent::from($draft->intent),
            edgeThesis: EdgeThesis::from($draft->edge_thesis),
            frequency: TradeFrequency::from($draft->frequency_expectation),
            holding: HoldingExpectation::from($draft->holding_expectation),
            regime: new RegimeExpectation(
                works: $this->regimes($draft->regime_works ?? []),
                avoid: $this->regimes($draft->regime_avoid ?? []),
            ),
            failureCriteria: FailureCriteria::fromArray($draft->failure_criteria),
            capitalPlan: CapitalPlan::fromArray($draft->capital_plan),
            confidence: (int) $draft->confidence,
            predictedFailure: PredictedFailure::from($draft->predicted_failure),
            expectations: ThesisExpectations::fromArray($draft->expectations),
        );
    }

    /** @return Regime[] */
    private function regimes(array $values): array
    {
        return array_values(array_filter(array_map(fn ($v) => Regime::tryFrom((string) $v), $values)));
    }

    private function hasFailureCriterion(StrategyDraft $draft): bool
    {
        $f = $draft->failure_criteria ?? [];

        return ! blank($f['max_drawdown_pct'] ?? null)
            || ! blank($f['min_win_rate_pct'] ?? null)
            || ! blank($f['min_profit_factor'] ?? null)
            || ! empty($f['beat_fd'])
            || ! blank($f['max_forward_deviation_pct'] ?? null);
    }

    private function countValid(array $conditions): int
    {
        return count(array_filter($conditions, fn ($c) => ! blank($c['left'] ?? null) && ! blank($c['op'] ?? null) && (! blank($c['right'] ?? null) || ! blank($c['rightNum'] ?? null))));
    }
}
