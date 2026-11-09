<?php

namespace App\Domain\Analytics\DTOs;

/** Closed real trades of a period split by one dimension (setup, wallet, setup_wallet or symbol). */
final readonly class SetupOutcomesResult
{
    /** @param list<SetupOutcomeRow> $rows */
    public function __construct(
        public Period $period,
        public Scope $scope,
        public string $by,
        public array $rows,
        public int $minSample,
        public int $totalTrades,
        public int $untagged,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'period' => ['label' => $this->period->label, 'start' => $this->period->start->toIso8601String(),
                'end' => $this->period->end->toIso8601String()],
            'by' => $this->by, 'min_sample' => $this->minSample, 'total_trades' => $this->totalTrades,
            'untagged' => $this->untagged, 'rows' => array_map(fn (SetupOutcomeRow $r) => $r->toArray(), $this->rows),
        ];
    }
}
