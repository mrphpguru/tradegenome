<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Enums\Regime;
use Carbon\CarbonImmutable;

/**
 * A completed trade enriched with its realized excursion (Validation context, Mode A
 * BacktestEngine) — a `TradeEvent` plus the numbers derivable from the bar path it spanned:
 * direction-aware return %, MFE % (max favorable excursion) and MAE % (max adverse excursion,
 * ≤ 0), and holding bars. Still NO money: no PnL, brokerage, taxes, or equity — those belong
 * to the later CapitalSimulator. (Distinct from the metrics-layer `ValueObjects\TradeResult`.)
 */
final readonly class TradeOutcome
{
    public function __construct(
        public Direction $direction,
        public CarbonImmutable $entryAt,
        public float $entryPrice,
        public CarbonImmutable $exitAt,
        public float $exitPrice,
        public float $returnPct,
        public float $mfePct,
        public float $maePct,
        public int $holdingBars,
        public ExitKind $exitReason,
        public ?Regime $regime = null, // market regime at entry (Phase 3A PF-by-regime); null/Unknown when unclassifiable
    ) {}
}
