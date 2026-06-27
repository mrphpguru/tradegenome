<?php

namespace App\Domain\Validation\Models;

use App\Domain\Validation\DTOs\CapitalPlan;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\StrategyThesisData;
use App\Domain\Validation\DTOs\ThesisExpectations;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;
use App\Domain\Validation\Exceptions\ThesisLockedException;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The Strategy Thesis (Pillar 3 spine). One pre-registered thesis per strategy definition,
 * declared before any evidence and **immutable once locked** — the contract the evidence engine
 * audits against. Mutating a locked thesis throws; this is enforced here, not by convention.
 */
class StrategyThesis extends Model
{
    protected $fillable = [
        'strategy_definition_id', 'user_id', 'intent', 'edge_thesis',
        'frequency_expectation', 'holding_expectation', 'regime_expectation',
        'failure_criteria', 'capital_plan', 'confidence', 'predicted_failure', 'expectations', 'locked_at',
    ];

    protected function casts(): array
    {
        return [
            'intent' => ThesisIntent::class,
            'edge_thesis' => EdgeThesis::class,
            'frequency_expectation' => TradeFrequency::class,
            'holding_expectation' => HoldingExpectation::class,
            'predicted_failure' => PredictedFailure::class,
            'regime_expectation' => 'array',
            'failure_criteria' => 'array',
            'capital_plan' => 'array',
            'expectations' => 'array',
            'confidence' => 'integer',
            'locked_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        // Sacred: a locked thesis can never be changed (docs/strategy-lab/STRATEGY_CREATION_WIZARD.md).
        static::updating(function (StrategyThesis $thesis) {
            if ($thesis->getOriginal('locked_at') !== null) {
                throw new ThesisLockedException('A locked Strategy Thesis is immutable and cannot be edited.');
            }
        });

        static::deleting(function (StrategyThesis $thesis) {
            // Direct deletes of a locked thesis are blocked. A DB-level cascade (the strategy
            // itself being deleted) bypasses Eloquent events, so it still cleans up correctly.
            if ($thesis->getOriginal('locked_at') !== null) {
                throw new ThesisLockedException('A locked Strategy Thesis cannot be deleted directly.');
            }
        });
    }

    /** Persist a thesis from the assembled wizard data; locks immediately by default. */
    public static function record(StrategyDefinition $strategy, User $user, StrategyThesisData $data, bool $lock = true): self
    {
        return self::create([
            'strategy_definition_id' => $strategy->id,
            'user_id' => $user->id,
            'intent' => $data->intent,
            'edge_thesis' => $data->edgeThesis,
            'frequency_expectation' => $data->frequency,
            'holding_expectation' => $data->holding,
            'regime_expectation' => $data->regime->toArray(),
            'failure_criteria' => $data->failureCriteria->toArray(),
            'capital_plan' => $data->capitalPlan->toArray(),
            'confidence' => $data->confidence,
            'predicted_failure' => $data->predictedFailure,
            'expectations' => $data->expectations?->toArray(),
            'locked_at' => $lock ? now() : null,
        ]);
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    public function lock(): void
    {
        if ($this->isLocked()) {
            return;
        }
        $this->forceFill(['locked_at' => now()])->save();
    }

    public function regime(): RegimeExpectation
    {
        return RegimeExpectation::fromArray($this->regime_expectation);
    }

    public function failureCriteria(): FailureCriteria
    {
        return FailureCriteria::fromArray($this->failure_criteria);
    }

    public function capitalPlan(): CapitalPlan
    {
        return CapitalPlan::fromArray($this->capital_plan);
    }

    public function expectations(): ThesisExpectations
    {
        return ThesisExpectations::fromArray($this->expectations);
    }

    public function toData(): StrategyThesisData
    {
        return new StrategyThesisData(
            intent: $this->intent,
            edgeThesis: $this->edge_thesis,
            frequency: $this->frequency_expectation,
            holding: $this->holding_expectation,
            regime: $this->regime(),
            failureCriteria: $this->failureCriteria(),
            capitalPlan: $this->capitalPlan(),
            confidence: $this->confidence,
            predictedFailure: $this->predicted_failure,
            expectations: $this->expectations(),
        );
    }

    /** @return BelongsTo<StrategyDefinition, $this> */
    public function strategy(): BelongsTo
    {
        return $this->belongsTo(StrategyDefinition::class, 'strategy_definition_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
