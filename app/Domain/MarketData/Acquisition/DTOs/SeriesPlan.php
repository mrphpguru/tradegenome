<?php

namespace App\Domain\MarketData\Acquisition\DTOs;

use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\Acquisition\Enums\CandleClass;

/**
 * One legacy `market_candles` series (instrument × segment × granularity × source × contract label)
 * and what the migration intends to do with it. Produced before anything is written, so the plan
 * can be reported and argued with before it becomes a fact.
 */
final readonly class SeriesPlan
{
    public function __construct(
        public string $instrument,
        public string $segment,
        public string $granularity,
        public string $source,
        public string $contractExpiry,
        public int $rows,
        public CandleClass $class,
        public ?int $instrumentId,
        public string $provider,
        public BarGrade $grade,
        public string $reason,
    ) {}

    public function isMigratable(): bool
    {
        return $this->class->migratesAutomatically() && $this->instrumentId !== null;
    }

    public function key(): string
    {
        return implode('|', [$this->instrument, $this->segment, $this->granularity, $this->source, $this->contractExpiry]);
    }
}
