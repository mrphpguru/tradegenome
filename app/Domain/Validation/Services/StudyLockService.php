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
     * Every reason this draft cannot be locked, trader-readable. Empty = lockable.
     *
     * @return string[]
     */
    public function lockBlockers(StrategyDraft $draft): array
    {
        $b = [];

        if (blank($draft->name)) {
            $b[] = 'Give the study a name.';
        }
        if (blank($draft->instrument) || blank($draft->timeframe)) {
            $b[] = 'Choose an instrument and timeframe.';
        }
        if ($draft->direction === 'both') {
            $b[] = 'DSL Gap — the engine runs one direction; create separate long and short studies.';
        }

        // Rules must exist and be expressible.
        $entry = $draft->rules['entry']['conditions'] ?? [];
        if ($this->countValid($entry) === 0) {
            $b[] = 'Add at least one entry condition.';
        } else {
            $result = $this->expressibility->check($this->engineRuleset($draft));
            if (! $result->ok) {
                $b[] = 'DSL Gap — '.$result->reason.' — cannot validate yet.';
            }
        }

        // Pillar 3 Law — the four that make a strategy "complete".
        if (blank($draft->edge_thesis)) {
            $b[] = 'Law: state WHY it should work (edge thesis).';
        }
        if (empty($draft->regime_works)) {
            $b[] = 'Law: state WHERE it should work (at least one regime).';
        }
        if (! $this->hasFailureCriterion($draft)) {
            $b[] = 'Law: state WHEN it fails (at least one kill-switch).';
        }
        if (blank($draft->capital_plan['mode'] ?? null)) {
            $b[] = 'Law: state HOW MUCH capital it deserves.';
        }

        // The rest of the thesis must be complete (the spine has no nullable beliefs).
        if (blank($draft->intent)) {
            $b[] = 'Pick your intent (why you are running this study).';
        }
        if (blank($draft->frequency_expectation)) {
            $b[] = 'Set the expected trade frequency.';
        }
        if (blank($draft->holding_expectation)) {
            $b[] = 'Set the expected holding period.';
        }
        if ($draft->confidence === null) {
            $b[] = 'Set your confidence before testing.';
        }
        if (blank($draft->predicted_failure)) {
            $b[] = 'Predict what you would blame if it fails (the fingerprint).';
        }

        return $b;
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
            throw new RuntimeException('Study is not ready to lock: '.implode(' ', $blockers));
        }

        return DB::transaction(function () use ($draft, $user) {
            $strategy = StrategyDefinition::create([
                'created_by' => $user->id,
                'name' => $draft->name,
                'instrument_scope' => [strtoupper((string) $draft->instrument)],
                'timeframe' => $draft->timeframe,
                'style' => Style::tryFrom((string) $draft->style) ?? Style::Intraday,
                'ruleset' => $this->engineRuleset($draft),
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
        return count(array_filter($conditions, fn ($c) => ! blank($c['left'] ?? null) && ! blank($c['op'] ?? null) && ! blank($c['right'] ?? null)));
    }
}
