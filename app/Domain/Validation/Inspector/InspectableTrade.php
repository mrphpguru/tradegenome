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
            ruleset: self::inspectorRuleset($strategy),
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

    /** Adapter: build from one forward-test trade (a TradeEvent). MFE/MAE aren't tracked forward yet. */
    public static function fromForward(StrategyDefinition $strategy, \App\Domain\Validation\DTOs\TradeEvent $t): self
    {
        return new self(
            strategyId: $strategy->id,
            strategyName: $strategy->name,
            ruleset: self::inspectorRuleset($strategy),
            instrument: strtoupper((string) ($strategy->instrument_scope[0] ?? '')),
            granularity: (string) ($strategy->timeframe ?: 'm1'),
            direction: $t->direction,
            entryAt: $t->entryAt,
            entryPrice: $t->entryPrice,
            exitAt: $t->exitAt,
            exitPrice: $t->exitPrice,
            exitReason: $t->exitReason,
            durationBars: $t->barsHeld,
            mfePct: 0.0,
            maePct: 0.0,
            entryQuantity: 1,
            legs: [],
            source: 'Forward',
        );
    }

    /**
     * The ruleset the inspector reads. A Process (sequential) strategy keeps its indicators in
     * process_json, not the flat ruleset — surface them here as a ruleset `indicators` block so the
     * inspector chart overlays the EMA/SMA/VWAP lines (the trader's visual entry check).
     *
     * @return array<string,mixed>
     */
    private static function inspectorRuleset(StrategyDefinition $strategy): array
    {
        $ruleset = $strategy->ruleset ?? [];

        $indicators = $strategy->process_json['indicators'] ?? null;
        if (is_array($indicators) && $indicators !== []) {
            $map = [];
            foreach ($indicators as $spec) {
                if (empty($spec['name']) || empty($spec['fn'])) {
                    continue;
                }
                $def = ['fn' => (string) $spec['fn'], 'input' => (string) ($spec['input'] ?? 'close')];
                if (($spec['period'] ?? null) !== null && $spec['period'] !== '') {
                    $def['period'] = (int) $spec['period'];
                }
                $map[(string) $spec['name']] = $def;
            }
            if ($map !== []) {
                $ruleset['indicators'] = $map;
            }
        }

        return $ruleset;
    }
}
