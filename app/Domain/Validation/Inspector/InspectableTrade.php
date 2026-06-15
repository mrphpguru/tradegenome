<?php

namespace App\Domain\Validation\Inspector;

use App\Domain\Validation\DTOs\TradeOutcome;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Position\PositionLeg;
use App\Domain\Validation\Position\PositionPlan;
use Carbon\CarbonImmutable;

/**
 * A single trade, normalised so the Trade Inspector is source-agnostic (TI-1). The same shape is
 * produced from a backtest TradeOutcome today, and — with no rework to the assembler or the modal
 * — from forward-test trades and real broker executions later. It carries everything the inspector
 * needs that isn't the candle path: identity, entry/exit, excursion, and the lot legs (for the
 * entry / partial / final markers).
 */
final readonly class InspectableTrade
{
    /** @param PositionLeg[] $legs */
    public function __construct(
        public ?int $strategyId,
        public string $strategyName,
        public array $ruleset,
        public string $instrument,
        public string $granularity,
        public Direction $direction,
        public CarbonImmutable $entryAt,
        public float $entryPrice,
        public CarbonImmutable $exitAt,
        public float $exitPrice,
        public ExitKind $exitReason,
        public int $durationBars,
        public float $mfePct,
        public float $maePct,
        public int $entryQuantity,
        public array $legs,
        public string $source,
    ) {}

    /** Adapter: build from one backtest outcome + its position legs. */
    public static function fromBacktest(StrategyDefinition $strategy, TradeOutcome $o, array $legs, ?PositionPlan $plan): self
    {
        return new self(
            strategyId: $strategy->id,
            strategyName: $strategy->name,
            ruleset: $strategy->ruleset ?? [],
            instrument: strtoupper((string) ($strategy->instrument_scope[0] ?? '')),
            granularity: (string) ($strategy->timeframe ?: 'm1'),
            direction: $o->direction,
            entryAt: $o->entryAt,
            entryPrice: $o->entryPrice,
            exitAt: $o->exitAt,
            exitPrice: $o->exitPrice,
            exitReason: $o->exitReason,
            durationBars: $o->holdingBars,
            mfePct: $o->mfePct,
            maePct: $o->maePct,
            entryQuantity: $plan?->entryQuantity ?? 1,
            legs: $legs,
            source: 'Backtest',
        );
    }
}
