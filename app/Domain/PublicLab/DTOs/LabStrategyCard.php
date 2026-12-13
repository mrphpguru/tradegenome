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
        public ?array $verdict = null,
        public ?float $randomBeatenPct = null,
        public ?string $coverThumb = null,
        public ?string $marketName = null,
        public bool $onPaper = true,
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
            $a['verdict'] ?? null,
            isset($a['random_beaten_pct']) ? (float) $a['random_beaten_pct'] : null,
            $a['cover']['thumb'] ?? null,
            $a['market_name'] ?? null,
            (bool) ($a['on_paper'] ?? true),
        );
    }

    /** Contract v9: rules written and fixed, the queue's test not finished yet (no result on the page). */
    public function testing(): bool
    {
        return $this->status === 'testing';
    }

    public function marketLabel(): string
    {
        return $this->marketName ?? ucfirst($this->market);
    }

    public function key(): string
    {
        return $this->id.'__'.$this->market;
    }
}
