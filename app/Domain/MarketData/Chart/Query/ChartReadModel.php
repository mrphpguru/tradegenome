<?php

namespace App\Domain\MarketData\Chart\Query;

use App\Domain\MarketData\Chart\DTOs\ChartRead;
use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Overlays\ChartOverlayRegistry;
use App\Domain\MarketData\Context\MarketContextResolver;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use Carbon\CarbonImmutable;

/**
 * The one read model behind the Market Detail chart. It:
 *   1. resolves the shared MarketContext (same instrument / session / expiry / capture as every
 *      other card — so overlays built later line up with the rest of the page);
 *   2. fetches candles for the chosen timeframe through the MarketDataProvider seam (never a broker
 *      API directly);
 *   3. asks the ChartOverlayRegistry for overlay layers (empty in Sprint 8).
 *
 * It derives on read, holds no state beyond a request-lived memo, and defines no market primitive —
 * candles come from the warehouse seam, overlays from their own providers. See
 * docs/architecture/CHART_ARCHITECTURE.md.
 */
final class ChartReadModel
{
    /** How far back to fetch per timeframe, sized for a readable first paint (~a few hundred bars). */
    private const LOOKBACK_DAYS = ['1m' => 3, '5m' => 10, '15m' => 30, '1h' => 90, '4h' => 240, '1d' => 800];

    /** Hard cap so a dense intraday history can't produce an unwieldy payload. */
    private const MAX_BARS = 1000;

    /** @var array<string, ChartRead> request-lived memo (this read model is bound scoped) */
    private array $memo = [];

    public function __construct(
        private readonly MarketContextResolver $context,
        private readonly MarketDataProvider $provider,
        private readonly InstrumentProfileRegistry $profiles,
        private readonly ChartOverlayRegistry $overlays,
    ) {}

    public function for(string $symbol, ?string $timeframe = null): ChartRead
    {
        return $this->memo[strtoupper(trim($symbol)).'|'.($timeframe ?? '')] ??= $this->compute($symbol, $timeframe);
    }

    public function timeframes(): array
    {
        return array_keys(self::LOOKBACK_DAYS);
    }

    private function compute(string $symbol, ?string $timeframe): ChartRead
    {
        $ctx = $this->context->resolve($symbol);
        $tf = $this->resolveTimeframe($timeframe);

        if ($ctx === null) {
            return ChartRead::empty(strtoupper(trim($symbol)), $tf->value);
        }

        $profile = $this->profiles->for($ctx->instrument);
        $to = $ctx->asOf;
        $from = $to->subDays(self::LOOKBACK_DAYS[$tf->value] ?? 10);

        $candles = $this->provider->getCandles(
            new MarketInstrument($ctx->instrument, $profile->market),
            $from,
            $to,
            $tf,
        );

        [$bars, $volume, $lastTime] = $this->shape($candles, $to);

        if ($bars === []) {
            return ChartRead::empty($ctx->instrument, $tf->value);
        }

        $window = new ChartWindow($ctx->instrument, $tf, $from, $to, self::MAX_BARS);

        return new ChartRead(
            instrument: $ctx->instrument,
            timeframe: $tf->value,
            bars: $bars,
            volume: $volume,
            overlays: $this->overlays->collect($ctx, $window),
            lastBarTime: $lastTime,
            // Freshness is the last CANDLE, not the option-chain capture — this is a price chart.
            // (The context still anchors instrument/expiry/capture for overlays built later.)
            asOf: $lastTime !== null
                ? CarbonImmutable::createFromTimestamp($lastTime)->timezone('Asia/Kolkata')->format('d M H:i')
                : null,
            hasData: true,
        );
    }

    /**
     * Candle[] → lightweight-charts arrays: ascending, strictly increasing epoch-second time,
     * capped to MAX_BARS. Mirrors the existing cockpit chart convention (LiquidityChartController).
     *
     * @param  array<int, Candle>  $candles
     * @return array{0: array<int, array>, 1: array<int, array>, 2: ?int}
     */
    private function shape(array $candles, CarbonImmutable $to): array
    {
        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($to)));
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);
        $candles = array_slice($candles, -self::MAX_BARS);

        $bars = [];
        $volume = [];
        $lastTime = null;
        foreach ($candles as $c) {
            $time = $c->timestamp->getTimestamp();
            if ($time === $lastTime) {
                continue; // lightweight-charts requires strictly increasing time
            }
            $lastTime = $time;

            $open = (float) $c->open;
            $close = (float) $c->close;
            $bars[] = ['time' => $time, 'open' => $open, 'high' => (float) $c->high, 'low' => (float) $c->low, 'close' => $close];

            if ($c->volume !== null) {
                $volume[] = [
                    'time' => $time,
                    'value' => (float) $c->volume,
                    'color' => $close >= $open ? 'rgba(34,197,94,0.5)' : 'rgba(239,68,68,0.5)',
                ];
            }
        }

        return [$bars, $volume, $lastTime];
    }

    private function resolveTimeframe(?string $timeframe): Timeframe
    {
        $tf = strtolower(trim((string) $timeframe));

        return Timeframe::tryFrom($tf) ?? Timeframe::M5;
    }
}
