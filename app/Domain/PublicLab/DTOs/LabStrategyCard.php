<?php

namespace App\Domain\PublicLab\DTOs;

/** One leaderboard row: a strategy on one market (index.json). */
final readonly class LabStrategyCard
{
    public function __construct(
        public string $id,
        public string $market,
        public string $name,
        public string $status,
        public ?string $timeframe,
        public LabStats $backtest,
        public LabStats $paper,
        public LabTag $tag,
    ) {}

    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['id'],
            (string) $a['market'],
            (string) $a['name'],
            (string) $a['status'],
            $a['timeframe'] ?? null,
            LabStats::fromArray($a['backtest'] ?? null),
            LabStats::fromArray($a['paper'] ?? null),
            LabTag::fromArray($a['tag']),
        );
    }

    public function key(): string
    {
        return $this->id.'__'.$this->market;
    }
}
