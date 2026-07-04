<?php

namespace App\Domain\MarketData\Structure\Strategy;

/**
 * A price-structure strategy expressed entirely as fact-query conditions + a risk model
 * (docs/smc-engine-clasic/20, 32). No candles, no indicators — the entry is a conjunction of
 * StructureConditionEvaluator conditions; the exit is a fixed structure-relative stop + R-multiple
 * target. This is the shape a house Playbook and, later, a user-built Strategy Factory strategy take.
 */
final readonly class StructureStrategy
{
    /**
     * @param  array<int,array{type:string,dir?:string,lookback?:int}>  $entry  all must hold to enter
     */
    public function __construct(
        public string $name,
        public string $direction,   // bullish | bearish
        public array $entry,
        public float $stopPct = 0.4, // initial stop as % of entry price
        public float $targetR = 2.0, // target = entry ± targetR × risk
        public int $warmup = 30,     // bars to skip so structure has formed
    ) {}

    public function isBullish(): bool
    {
        return $this->direction === 'bullish';
    }

    /** @return array<string,mixed> the spec stored on a StrategyDefinition (metadata_json.structure). */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'direction' => $this->direction,
            'entry' => $this->entry,
            'stop_pct' => $this->stopPct,
            'target_r' => $this->targetR,
            'warmup' => $this->warmup,
        ];
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            name: (string) ($a['name'] ?? 'Structure strategy'),
            direction: (string) ($a['direction'] ?? 'bullish'),
            entry: (array) ($a['entry'] ?? []),
            stopPct: (float) ($a['stop_pct'] ?? 0.4),
            targetR: (float) ($a['target_r'] ?? 2.0),
            warmup: (int) ($a['warmup'] ?? 30),
        );
    }
}
