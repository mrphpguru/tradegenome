<?php

namespace App\Domain\Migration\DTOs;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Trades\Models\Trade;
use Carbon\CarbonImmutable;

/**
 * Per-trade transform plan. Built by MigrationPlanCalculator during
 * dry-run. Fields are nullable because anomalous trades may not produce
 * complete plans (e.g. quantity=0 trade can't have a leg).
 *
 * `anomalies` is the load-bearing field — empty means migration-ready,
 * non-empty means halt.
 */
final readonly class LegacyTradeDiff
{
    /**
     * @param  list<MigrationAnomaly>  $anomalies
     */
    public function __construct(
        public Trade $legacy,
        public ?Direction $inferredDirection,
        public ?ExecutionStatus $mappedStatus,
        public ?CarbonImmutable $plannedAt,
        public ?CarbonImmutable $openedAt,
        public ?CarbonImmutable $closedAt,
        public ?string $proposedRealizedPnl,
        public bool $willCreateEntryLeg,
        public bool $willCreateExitLeg,
        public array $anomalies,
    ) {
    }

    public function hasAnomalies(): bool
    {
        return $this->anomalies !== [];
    }
}
