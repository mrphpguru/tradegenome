<?php

namespace App\Domain\Analytics\DTOs;

/**
 * One group of closed real trades (by setup, wallet, setup × wallet or symbol) for the SetupOutcomesReport.
 * Every value carries its sample size; `enoughData` is false below the report's minimum sample.
 */
final readonly class SetupOutcomeRow
{
    public function __construct(
        public string $key,
        public string $label,
        public int $trades,
        public int $wins,
        public int $losses,
        public MetricValue $winRate,
        public MetricValue $averageR,
        public MetricValue $expectancy,
        public string $totalPnl,
        public bool $enoughData,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key, 'label' => $this->label, 'trades' => $this->trades, 'wins' => $this->wins,
            'losses' => $this->losses, 'win_rate' => $this->winRate->sampleSize ? $this->winRate->value : null,
            'avg_r' => $this->averageR->sampleSize ? $this->averageR->value : null, 'r_sample' => $this->averageR->sampleSize,
            'expectancy' => $this->expectancy->sampleSize ? $this->expectancy->value : null, 'total_pnl' => $this->totalPnl,
            'enough_data' => $this->enoughData,
        ];
    }
}
