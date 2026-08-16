<?php

namespace App\Domain\MarketData\Chart\Query;

use App\Domain\MarketData\Chart\DTOs\ChartRead;
use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Overlays\ChartOverlayRegistry;
use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;
use App\Domain\MarketData\PointInTime\PointInTimeMarketData;
use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\MarketData\Time\MarketContextBinding;
use App\Domain\MarketData\Time\Models\MarketContext as MarketContextModel;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use Carbon\CarbonImmutable;

/**
 * The one read model behind the Market Detail chart. It:
 *   1. resolves the shared InstrumentContext (same instrument / session / expiry / capture as every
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
    private const LOOKBACK_DAYS = ['m1' => 3, 'm5' => 10, 'm15' => 30, 'h1' => 90, 'h4' => 240, 'd1' => 800];

    /** Hard cap so a dense intraday history can't produce an unwieldy payload. */
    private const MAX_BARS = 1000;

    /** @var array<string, ChartRead> request-lived memo (this read model is bound scoped) */
    private array $memo = [];

    public function __construct(
        private readonly InstrumentContextResolver $context,
        private readonly MarketDataProvider $provider,
        private readonly InstrumentProfileRegistry $profiles,
        private readonly ChartOverlayRegistry $overlays,
        private readonly MarketContextBinding $binding,
        private readonly PointInTimeMarketData $pointInTime,
        private readonly InstrumentRegistry $registry,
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
        $replay = $this->replayContext();

        // In LIVE the instrument context is what anchors the window, so without one there is
        // nothing to draw. In REPLAY the cursor anchors it instead: a price chart should not need
        // an option board to exist before it can render bars, and requiring one would make an
        // instrument with candles but no captured chain silently un-replayable.
        if ($ctx === null && $replay === null) {
            return ChartRead::empty(strtoupper(trim($symbol)), $tf->value);
        }

        $instrument = $ctx?->instrument ?? strtoupper(trim($symbol));
        $profile = $this->profiles->for($instrument);
        $to = $replay?->cursor() ?? $ctx->asOf;
        $from = $to->subDays(self::LOOKBACK_DAYS[$tf->value] ?? 10);

        // Under a replay cursor the provider seam is not merely unnecessary, it is wrong: a broker
        // API answers about today whatever instant we claim to be examining, so a single call would
        // put live prices on a historical chart with nothing to mark them as such. Canonical stored
        // bars are the only honest source for a past instant, and PointInTimeMarketData is the one
        // service allowed to decide which of them were visible then.
        $candles = $this->replayContext() !== null
            ? $this->canonicalCandles($instrument, $tf, $from, $to)
            : $this->provider->getCandles(
                new MarketInstrument($instrument, $profile->market),
                $from,
                $to,
                $tf,
            );

        [$bars, $volume, $lastTime] = $this->shape($candles, $to);

        if ($bars === []) {
            return ChartRead::empty($instrument, $tf->value);
        }

        $window = new ChartWindow($instrument, $tf, $from, $to, self::MAX_BARS);

        return new ChartRead(
            instrument: $instrument,
            timeframe: $tf->value,
            bars: $bars,
            volume: $volume,
            // Overlays are built from the instrument context (expiry, pinned capture). Under a
            // replay cursor with no captured chain there is no such context, and an overlay drawn
            // without one would be describing a different instrument state than the bars below it.
            // No overlays is the honest answer; empty is not a degraded chart, it is a bare one.
            overlays: $ctx !== null ? $this->overlays->collect($ctx, $window) : [],
            lastBarTime: $lastTime,
            // Freshness is the last CANDLE, not the option-chain capture — this is a price chart.
            // (The context still anchors instrument/expiry/capture for overlays built later.)
            asOf: $lastTime !== null
                ? CarbonImmutable::createFromTimestamp($lastTime)->timezone('Asia/Kolkata')->format('d M H:i')
                : null,
            hasData: true,
        );
    }

    /** The bound context when it is a replay cursor; null in LIVE or with nothing bound. */
    private function replayContext(): ?MarketContextModel
    {
        $context = $this->binding->currentOrNull();

        return $context?->isReplay() === true ? $context : null;
    }

    /**
     * Canonical bars at the replay cursor, mapped into the Candle shape {@see shape()} expects.
     *
     * Reads through PointInTimeMarketData rather than the dataset gateway directly, so the
     * "nothing after the cursor" rule is enforced by the one service that owns it instead of being
     * restated here — a second copy of that rule is a second chance to get it wrong.
     *
     * @return array<int, Candle>
     */
    private function canonicalCandles(string $symbol, Timeframe $tf, CarbonImmutable $from, CarbonImmutable $to): array
    {
        // Timeframe and Granularity share the same vocabulary ('m1', 'm15', 'd1'), so this is a
        // direct lookup rather than a translation. tryFrom still guards the case where the two
        // enums drift apart later — a silent miss would render an empty chart with no explanation.
        $granularity = Granularity::tryFrom($tf->value);
        $instrument = $this->registry->primaryForUnderlying($symbol);

        if ($granularity === null || $instrument === null) {
            return [];
        }

        $bars = $this->pointInTime->bars(
            $instrument,
            $granularity,
            new TimeWindow($from->utc(), $to->utc(), $granularity),
            $this->binding->current()->cursor(),
        );

        // Candle carries OHLC as strings (it is a transport DTO, not an arithmetic one), so the
        // numeric bars are stringified rather than cast.
        return array_map(fn (Bar $bar) => new Candle(
            timestamp: $bar->ts->utc(),
            open: (string) $bar->open,
            high: (string) $bar->high,
            low: (string) $bar->low,
            close: (string) $bar->close,
            volume: $bar->volume === null ? null : (string) $bar->volume,
            openInterest: $bar->oi === null ? null : (string) $bar->oi,
        ), $bars);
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
