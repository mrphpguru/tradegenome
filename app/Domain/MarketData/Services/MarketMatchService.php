<?php

namespace App\Domain\MarketData\Services;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\MarketData\DTOs\MarketMatchScore;
use Carbon\CarbonImmutable;

/**
 * MK-1's moat in code: the user's edge, conditioned on the current market regime —
 * "is today *your* kind of market?". Classifies today's regime from the market-data
 * warehouse (RegimeClassifier), then asks the analytics facade for this instrument's
 * closed outcomes and keeps only the trades whose own stored regime matches today's.
 *
 * Boundaries honoured: regime classification of *today's market* stays in MarketData;
 * outcome data comes through AnalyticsService (the facade-only invariant), never a raw
 * execution query. Descriptive — the score is the user's own record, not a market call.
 */
final class MarketMatchService
{
    /** Trades in today's regime needed before a Match score is shown (else cold-start). */
    public const MIN_SAMPLE = 5;

    private const LOOKBACK_DAYS = 365;

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly RegimeClassifier $regimes,
    ) {}

    public function forToday(int $userId, string $symbol): MarketMatchScore
    {
        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $label = $this->regimes->classify($symbol, $today);
        $regime = $this->mapRegime($label);

        $end = CarbonImmutable::now('Asia/Kolkata');
        $period = new Period(
            start: $end->subDays(self::LOOKBACK_DAYS),
            end: $end,
            granularity: PeriodGranularity::Custom,
            label: 'Trailing '.self::LOOKBACK_DAYS.'d',
        );

        $rows = $this->analytics->instrumentOutcomes($period, new Scope(userId: $userId, symbol: $symbol))->rows;

        // Keep only trades whose own stored regime matches today's classified regime.
        $bucket = $regime === null
            ? []
            : array_values(array_filter($rows, fn ($r) => $r->marketRegime === $regime));

        $n = count($bucket);
        $sufficient = $n >= self::MIN_SAMPLE;
        [$winRate, $avgR] = $this->aggregate($bucket);

        return new MarketMatchScore(
            symbol: $symbol,
            regimeLabel: $label === 'Unknown' ? null : $label,
            sampleSize: $n,
            needed: self::MIN_SAMPLE,
            sufficient: $sufficient,
            score: $sufficient ? $this->scoreFrom($avgR, $winRate) : null,
            avgR: $avgR,
            winRate: $winRate,
            byDirection: [
                'long' => $this->aggregateDir($bucket, Direction::Long),
                'short' => $this->aggregateDir($bucket, Direction::Short),
            ],
        );
    }

    private function mapRegime(string $label): ?MarketRegime
    {
        return match ($label) {
            'Trending Up' => MarketRegime::TrendingUp,
            'Trending Down' => MarketRegime::TrendingDown,
            'Volatile' => MarketRegime::Volatile,
            'Range Bound' => MarketRegime::Ranging,
            'Low Volatility' => MarketRegime::Quiet,
            default => null,
        };
    }

    /**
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

    /**
     * @param  array<int, \App\Domain\Analytics\DTOs\InstrumentOutcomeRow>  $rows
     * @return array{n: int, winRate: ?float, avgR: ?float}
     */
    private function aggregateDir(array $rows, Direction $dir): array
    {
        $filtered = array_values(array_filter($rows, fn ($r) => $r->direction === $dir));
        [$winRate, $avgR] = $this->aggregate($filtered);

        return ['n' => count($filtered), 'winRate' => $winRate, 'avgR' => $avgR];
    }

    /**
     * Transparent 0–100: 60% weight on avg-R (the edge), 40% on win rate. avg-R maps
     * linearly −1R→0, 0R→50, +1R→100 (clamped). Not a judgment — a restatement of the
     * user's own outcomes on one axis.
     */
    private function scoreFrom(?float $avgR, ?float $winRate): int
    {
        $rComp = $avgR === null ? null : max(0.0, min(100.0, 50 + $avgR * 50));
        $wComp = $winRate === null ? null : $winRate * 100;

        if ($rComp === null && $wComp === null) {
            return 50;
        }
        if ($rComp === null) {
            return (int) round($wComp);
        }
        if ($wComp === null) {
            return (int) round($rComp);
        }

        return (int) round(0.6 * $rComp + 0.4 * $wComp);
    }
}
