<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;

/**
 * The complete pre-registered Strategy Thesis as one in-memory object (docs/
 * strategy-lab/STRATEGY_CREATION_WIZARD.md). What the wizard assembles before lock and what every downstream
 * surface (Detail / Backtest / Forward / Compare / Journal) reads. Pure data; persistence lives
 * on the StrategyThesis model.
 */
final readonly class StrategyThesisData
{
    public function __construct(
        public ThesisIntent $intent,
        public EdgeThesis $edgeThesis,
        public TradeFrequency $frequency,
        public HoldingExpectation $holding,
        public RegimeExpectation $regime,
        public FailureCriteria $failureCriteria,
        public CapitalPlan $capitalPlan,
        public int $confidence,
        public PredictedFailure $predictedFailure,
        public ?ThesisExpectations $expectations = null,
    ) {}
}
