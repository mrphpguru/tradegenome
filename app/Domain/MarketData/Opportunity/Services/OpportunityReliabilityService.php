<?php

namespace App\Domain\MarketData\Opportunity\Services;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityReliability;
use App\Domain\MarketData\Opportunity\Enums\ReliabilityTier;
use Carbon\CarbonImmutable;

/**
 * OE-1 · the personal annotation behind an opportunity — the trader's OWN record with
 * this instrument. Sourced ONLY through AnalyticsService (the facade-only invariant —
 * never a raw execution query) and scoped to the user (single-tenant invariant).
 *
 * Below MIN_SAMPLE closed trades there is no honest number to show, so it returns the
 * insufficient reliability (the card renders "Not enough data yet") rather than
 * fabricating a win rate. The execution record does not tag trades by opportunity
 * pattern, so reliability keys on the instrument — the honest granularity the data
 * actually supports (the same basis MK-1's MarketMatchService uses).
 */
final class OpportunityReliabilityService
{
    public const MIN_SAMPLE = 5;

    private const LOOKBACK_DAYS = 365;

    public function __construct(
        private readonly AnalyticsService $analytics,
    ) {}

    public function forInstrument(int $userId, string $symbol): OpportunityReliability
    {
        $end = CarbonImmutable::now('Asia/Kolkata');
        $period = new Period(
            start: $end->subDays(self::LOOKBACK_DAYS),
            end: $end,
            granularity: PeriodGranularity::Custom,
            label: 'Trailing '.self::LOOKBACK_DAYS.'d',
        );

        $rows = $this->analytics
            ->instrumentOutcomes($period, new Scope(userId: $userId, symbol: $symbol))
            ->rows;

        $n = count($rows);
        if ($n < self::MIN_SAMPLE) {
            return OpportunityReliability::insufficient($n, self::MIN_SAMPLE);
        }

        [$winRate, $avgR] = $this->aggregate($rows);

        return new OpportunityReliability(
            winRate: $winRate,
            sampleSize: $n,
            needed: self::MIN_SAMPLE,
            avgR: $avgR,
            tier: ReliabilityTier::fromSample($n, self::MIN_SAMPLE),
            sufficient: true,
        );
    }

    /**
     * Win rate + average R from the trader's own closed trades. Win/loss follow the
     * WinRate metric exactly (pnl > 0 win, < 0 loss, 0 neither). bcmath, truncating.
     *
     * @param  array<int, \App\Domain\Analytics\DTOs\InstrumentOutcomeRow>  $rows
     * @return array{0: ?float, 1: ?float} [winRate 0-1, avgR]
     */
    private function aggregate(array $rows): array
    {
        $wins = 0;
        $losses = 0;
        $rSum = '0';
        $rCount = 0;

        foreach ($rows as $r) {
            if ($r->isWin) {
                $wins++;
            } elseif ($r->isLoss) {
                $losses++;
            }
            if ($r->realizedR !== null) {
                $rSum = bcadd($rSum, $r->realizedR, 4);
                $rCount++;
            }
        }

        $decided = $wins + $losses;

        return [
            $decided > 0 ? (float) bcdiv((string) $wins, (string) $decided, 4) : null,
            $rCount > 0 ? (float) bcdiv($rSum, (string) $rCount, 2) : null,
        ];
    }
}
