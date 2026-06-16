<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\MarketRegime;
use Carbon\CarbonImmutable;

/**
 * One closed execution reduced to the fields the market-data layer needs to compute
 * a regime-conditioned edge (MK-1 Market Match). Carries the execution's *stored*
 * `market_regime` — that is execution data, not a market-data classification, so it
 * is exposed here without the analytics layer depending on RegimeClassifier.
 *
 * Win/loss follow the WinRate metric exactly: realized_pnl > 0 is a win, < 0 a loss,
 * 0 is neither (breakeven excluded from both).
 */
final readonly class InstrumentOutcomeRow
{
    public function __construct(
        public CarbonImmutable $closedAt,
        public ?MarketRegime $marketRegime,
        public ?Direction $direction,
        public ?string $realizedR,
        public string $realizedPnl,
        public bool $isWin,
        public bool $isLoss,
    ) {}
}
