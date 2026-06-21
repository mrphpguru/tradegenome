<?php

namespace App\Domain\MarketData\Liquidity\Services;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityCandidate;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityInputs;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use Carbon\CarbonImmutable;

/**
 * LE-1A Step 2 · the ONLY place liquidity-level math lives — turns candles (+ an optional
 * chain snapshot) into the flat list of RAW candidates inside `LiquidityInputs`. Pure and
 * deterministic: no I/O, no clock (takes `asOf`), same inputs ⇒ identical output.
 *
 * Extracts the ten LE-1A Phase-1 sources (7 price + 3 OI), each gated by the profile's
 * toggle. Phase-2/3 sources (Weekly, Gaps, Equal Highs/Lows) remain valid enum cases with
 * no extractor yet — supported by the architecture, simply not emitted. No scoring,
 * freshness, confluence, ranking, or barrier selection happens here.
 */
final class LiquidityInputsBuilder
{
    private const ATR_PERIOD = 14;

    public function build(
        array $candles,
        ?ChainLiquiditySnapshot $chain,
        LiquidityProfile $profile,
        CarbonImmutable $asOf,
    ): LiquidityInputs {
        $candles = $this->sortedUpTo($candles, $asOf);

        if ($candles === []) {
            return new LiquidityInputs($profile->symbol, $asOf, $profile->workingTimeframe, 0.0, 0.0, []);
        }

        $currentPrice = (float) $candles[count($candles) - 1]->close;
        $atr = $this->atr($candles);

        $candidates = array_merge(
            $this->priceCandidates($candles, $profile),
            $chain !== null ? $this->chainCandidates($chain, $profile) : [],
        );

        return new LiquidityInputs(
            instrument: $profile->symbol,
            asOf: $asOf,
            timeframe: $profile->workingTimeframe,
            currentPrice: $currentPrice,
            atr: $atr,
            candidates: $this->deterministicOrder($candidates),
        );
    }

    // ── price tier ───────────────────────────────────────────────────────────

    /**
     * @param array<int, Candle> $candles
     * @return array<int, LiquidityCandidate>
     */
    private function priceCandidates(array $candles, LiquidityProfile $profile): array
    {
        $byDay = $this->groupByTradingDay($candles);
        $days = array_keys($byDay);          // ascending date strings
        $currentDay = end($days);
        $prevDay = count($days) >= 2 ? $days[count($days) - 2] : null;

        $out = [];

        // Previous Day High / Low
        if ($prevDay !== null) {
            $prev = $byDay[$prevDay];
            if ($profile->isEnabled(LiquiditySourceType::PrevDayHigh)) {
                $out[] = $this->extreme($prev, LiquiditySourceType::PrevDayHigh, true);
            }
            if ($profile->isEnabled(LiquiditySourceType::PrevDayLow)) {
                $out[] = $this->extreme($prev, LiquiditySourceType::PrevDayLow, false);
            }
        }

        // Session High / Low (current day)
        $session = $byDay[$currentDay];
        if ($profile->isEnabled(LiquiditySourceType::SessionHigh)) {
            $out[] = $this->extreme($session, LiquiditySourceType::SessionHigh, true);
        }
        if ($profile->isEnabled(LiquiditySourceType::SessionLow)) {
            $out[] = $this->extreme($session, LiquiditySourceType::SessionLow, false);
        }

        // Swing Highs / Lows (fractal pivots over the whole window)
        $out = array_merge($out, $this->swings($candles, $profile));

        // Round Numbers (the round grid within the traded range)
        if ($profile->isEnabled(LiquiditySourceType::RoundNumber)) {
            $out = array_merge($out, $this->roundNumbers($candles, $profile));
        }

        return $out;
    }

    /**
     * @param array<int, Candle> $dayCandles
     */
    private function extreme(array $dayCandles, LiquiditySourceType $source, bool $high): LiquidityCandidate
    {
        $best = null;
        $bestVal = null;
        foreach ($dayCandles as $c) {
            $v = (float) ($high ? $c->high : $c->low);
            if ($bestVal === null || ($high ? $v > $bestVal : $v < $bestVal)) {
                $bestVal = $v;
                $best = $c;
            }
        }

        return new LiquidityCandidate($source, $bestVal, $best->timestamp, ['day' => $best->timestamp->toDateString()]);
    }

    /**
     * @param array<int, Candle> $candles
     * @return array<int, LiquidityCandidate>
     */
    private function swings(array $candles, LiquidityProfile $profile): array
    {
        $n = $profile->swingLookback;
        $count = count($candles);
        $out = [];

        $wantHigh = $profile->isEnabled(LiquiditySourceType::SwingHigh);
        $wantLow = $profile->isEnabled(LiquiditySourceType::SwingLow);

        for ($i = $n; $i < $count - $n; $i++) {
            $high = (float) $candles[$i]->high;
            $low = (float) $candles[$i]->low;
            $isHigh = true;
            $isLow = true;

            for ($k = 1; $k <= $n; $k++) {
                if ((float) $candles[$i - $k]->high >= $high || (float) $candles[$i + $k]->high >= $high) {
                    $isHigh = false;
                }
                if ((float) $candles[$i - $k]->low <= $low || (float) $candles[$i + $k]->low <= $low) {
                    $isLow = false;
                }
            }

            if ($wantHigh && $isHigh) {
                $out[] = new LiquidityCandidate(LiquiditySourceType::SwingHigh, $high, $candles[$i]->timestamp, ['lookback' => $n]);
            }
            if ($wantLow && $isLow) {
                $out[] = new LiquidityCandidate(LiquiditySourceType::SwingLow, $low, $candles[$i]->timestamp, ['lookback' => $n]);
            }
        }

        return $out;
    }

    /**
     * @param array<int, Candle> $candles
     * @return array<int, LiquidityCandidate>
     */
    private function roundNumbers(array $candles, LiquidityProfile $profile): array
    {
        $step = $profile->roundStep;
        if ($step <= 0) {
            return [];
        }

        $minLow = null;
        $maxHigh = null;
        foreach ($candles as $c) {
            $low = (float) $c->low;
            $high = (float) $c->high;
            $minLow = $minLow === null ? $low : min($minLow, $low);
            $maxHigh = $maxHigh === null ? $high : max($maxHigh, $high);
        }

        $first = (int) ceil($minLow / $step);
        $last = (int) floor($maxHigh / $step);

        $out = [];
        for ($k = $first; $k <= $last; $k++) {
            $price = $k * $step;
            $out[] = new LiquidityCandidate(LiquiditySourceType::RoundNumber, $price, null, ['step' => $step]);
        }

        return $out;
    }

    // ── derivative tier (optional) ─────────────────────────────────────────────

    /**
     * @return array<int, LiquidityCandidate>
     */
    private function chainCandidates(ChainLiquiditySnapshot $chain, LiquidityProfile $profile): array
    {
        $out = [];

        if ($profile->isEnabled(LiquiditySourceType::OiCallWall)) {
            foreach ($chain->callWalls as $wall) {
                $out[] = new LiquidityCandidate(LiquiditySourceType::OiCallWall, (float) $wall['strike'], $chain->capturedAt, ['oi' => $wall['oi']]);
            }
        }

        if ($profile->isEnabled(LiquiditySourceType::OiPutWall)) {
            foreach ($chain->putWalls as $wall) {
                $out[] = new LiquidityCandidate(LiquiditySourceType::OiPutWall, (float) $wall['strike'], $chain->capturedAt, ['oi' => $wall['oi']]);
            }
        }

        if ($profile->isEnabled(LiquiditySourceType::OiMigrationZone)) {
            foreach ($chain->migrations as $m) {
                if ((float) $m['shift'] === 0.0) {
                    continue; // no migration — nothing moved
                }
                $out[] = new LiquidityCandidate(
                    LiquiditySourceType::OiMigrationZone,
                    (float) $m['to'],
                    $chain->capturedAt,
                    ['side' => $m['side'], 'from' => (float) $m['from'], 'to' => (float) $m['to'], 'shift' => (float) $m['shift']],
                );
            }
        }

        return $out;
    }

    // ── helpers ────────────────────────────────────────────────────────────────

    /**
     * Stable ordering so the same inputs always yield the same sequence: by source
     * (enum declaration order), then price ascending, then timestamp.
     *
     * @param array<int, LiquidityCandidate> $candidates
     * @return array<int, LiquidityCandidate>
     */
    private function deterministicOrder(array $candidates): array
    {
        $order = array_flip(array_map(static fn ($c) => $c->value, LiquiditySourceType::cases()));

        usort($candidates, static function (LiquidityCandidate $a, LiquidityCandidate $b) use ($order) {
            return [$order[$a->source->value], $a->price, $a->timestamp?->getTimestamp() ?? 0]
                <=> [$order[$b->source->value], $b->price, $b->timestamp?->getTimestamp() ?? 0];
        });

        return array_values($candidates);
    }

    /**
     * @param array<int, Candle> $candles
     * @return array<string, array<int, Candle>>
     */
    private function groupByTradingDay(array $candles): array
    {
        $byDay = [];
        foreach ($candles as $c) {
            $byDay[$c->timestamp->toDateString()][] = $c;
        }
        ksort($byDay);

        return $byDay;
    }

    /**
     * Wilder-style ATR as the instrument-agnostic normalization base for later steps
     * (a factual price measurement, not a score). Simple mean of the last N true ranges.
     *
     * @param array<int, Candle> $candles
     */
    private function atr(array $candles): float
    {
        $trs = [];
        for ($i = 1, $n = count($candles); $i < $n; $i++) {
            $high = (float) $candles[$i]->high;
            $low = (float) $candles[$i]->low;
            $prevClose = (float) $candles[$i - 1]->close;
            $trs[] = max($high - $low, abs($high - $prevClose), abs($low - $prevClose));
        }

        if ($trs === []) {
            return 0.0;
        }

        $window = array_slice($trs, -self::ATR_PERIOD);

        return array_sum($window) / count($window);
    }

    /**
     * @param array<int, Candle> $candles
     * @return array<int, Candle>
     */
    private function sortedUpTo(array $candles, CarbonImmutable $asOf): array
    {
        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($asOf)));
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);

        return $candles;
    }
}
