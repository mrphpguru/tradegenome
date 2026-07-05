<?php

namespace App\Domain\MarketData\Structure\Strategy;

/**
 * A price-structure strategy expressed entirely as fact-query conditions + a risk model
 * (docs/smc-engine-clasic/20, 32). No candles, no indicators. Editable in the Structure Strategy
 * Builder: each condition can be enabled/disabled and parameterised; the set is combined by `logic`
 * (all = AND, any = OR). The risk model is a fixed structure-relative stop + R-multiple target, with
 * a cooldown between trades. Kept simple for MVP but shaped to expand (sizing / sessions / concurrency).
 */
final readonly class StructureStrategy
{
    /**
     * @param  array<int,array{type:string,dir?:string,lookback?:int,enabled?:bool}>  $entry
     */
    public function __construct(
        public string $name,
        public string $direction,          // bullish | bearish
        public array $entry,
        public float $stopPct = 0.4,       // initial stop as % of entry price
        public float $targetR = 2.0,       // target = entry ± targetR × risk
        public int $warmup = 30,           // bars to skip so structure has formed
        public string $logic = 'all',      // all = AND, any = OR
        public int $cooldown = 0,          // bars to wait after a trade before re-entering
        public int $maxConcurrent = 1,     // MVP: one position at a time
        public ?array $optionScope = null, // cross-engine: ['underlying','series','cadence'] for Option.* conditions
    ) {}

    public function isBullish(): bool
    {
        return $this->direction === 'bullish';
    }

    /** @return array<int,array{type:string,dir?:string,lookback?:int,enabled?:bool}> only enabled conditions */
    public function enabledEntry(): array
    {
        return array_values(array_filter($this->entry, fn ($c) => ($c['enabled'] ?? true) === true));
    }

    /** @return array<string,mixed> the spec stored on a StrategyDefinition (metadata_json.structure). */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'direction' => $this->direction,
            'logic' => $this->logic,
            'entry' => array_map(fn ($c) => [
                'type' => $c['type'],
                'dir' => $c['dir'] ?? $this->direction,
                'lookback' => $c['lookback'] ?? 10,
                'enabled' => $c['enabled'] ?? true,
            ], $this->entry),
            'risk' => [
                'stop_pct' => $this->stopPct,
                'target_r' => $this->targetR,
                'cooldown' => $this->cooldown,
                'max_concurrent' => $this->maxConcurrent,
            ],
            'option_scope' => $this->optionScope,
        ];
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        $risk = $a['risk'] ?? [];

        return new self(
            name: (string) ($a['name'] ?? 'Structure strategy'),
            direction: (string) ($a['direction'] ?? 'bullish'),
            entry: array_values((array) ($a['entry'] ?? [])),
            stopPct: (float) ($risk['stop_pct'] ?? $a['stop_pct'] ?? 0.4),
            targetR: (float) ($risk['target_r'] ?? $a['target_r'] ?? 2.0),
            warmup: (int) ($a['warmup'] ?? 30),
            logic: (string) ($a['logic'] ?? 'all'),
            cooldown: (int) ($risk['cooldown'] ?? 0),
            maxConcurrent: (int) ($risk['max_concurrent'] ?? 1),
            optionScope: isset($a['option_scope']) && is_array($a['option_scope']) ? $a['option_scope'] : null,
        );
    }
}
