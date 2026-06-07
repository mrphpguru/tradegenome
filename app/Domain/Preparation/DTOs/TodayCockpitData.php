<?php

namespace App\Domain\Preparation\DTOs;

use App\Domain\Analytics\DTOs\OutcomeBaselineResult;
use App\Domain\Preparation\DTOs\DailyScorecard;
use App\Domain\Preparation\Models\DailyPreparation;
use Illuminate\Support\Collection;

/**
 * Everything the /admin/today cockpit renders, assembled in one pass from
 * the Preparation, Execution, Journal, Analytics and AI-Insight contexts.
 *
 * Read-only view model — derive-on-read, no persistence of its own.
 */
final readonly class TodayCockpitData
{
    public function __construct(
        public string $tradingDate,
        public DailyPreparation $preparation,
        // MORNING — plans (each with scenarios, strategy, taken executions)
        public Collection $plans,
        // LIVE — currently open / planned executions
        public Collection $openExecutions,
        public Collection $plannedExecutions,
        // EVENING — what closed today + review/journal state
        public Collection $closedToday,
        public float $dayRealizedPnl,
        public int $needsReviewCount,
        public ?string $latestLesson,
        // PERIODIC — trailing process snapshot (descriptive, derive-on-read)
        public ?OutcomeBaselineResult $trailing,
        /** @var array<int, OutcomeBaselineResult|null> pre-trade intel keyed by trade_plan id */
        public array $planIntel,
        // PROCESS — daily scorecard (derive-on-read, process quality not P&L)
        public DailyScorecard $scorecard,
    ) {
    }
}
