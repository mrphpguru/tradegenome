<?php

namespace App\Http\Controllers;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Liquidity\Contracts\ChainSnapshotProvider;
use App\Domain\MarketData\Liquidity\Detectors\SwingHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\SwingLowDetector;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityResult;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Services\LiquidityEngine;
use App\Domain\MarketData\Liquidity\Services\LiquidityInputsBuilder;
use App\Domain\MarketData\Liquidity\Services\LiquidityProfileRegistry;
use App\Domain\MarketData\Liquidity\Support\LiquidityLabels;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * Read-only feed for the Trader Cockpit's "liquidity on chart" modal: recent candles +
 * the curated LE liquidity levels (barriers / nearest / major / sweep), so the front end
 * can draw the instrument's price action with each level marked. Same engine output the
 * Card 1 surface shows — just plotted against the tape.
 */
final class LiquidityChartController extends Controller
{
    /** Mirrors the cockpit instrument allow-list. */
    private const ALLOWED = ['NIFTY', 'BANKNIFTY', 'NATURALGAS', 'CRUDEOIL', 'SENSEX'];

    /** Cap the candle payload for a readable, lightweight chart. */
    private const MAX_BARS = 600;

    public function __construct(
        private readonly MarketDataProvider $provider,
        private readonly LiquidityEngine $liquidity,
        private readonly LiquidityProfileRegistry $registry,
        private readonly ChainSnapshotProvider $chains,
    ) {}

    public function __invoke(string $symbol): JsonResponse
    {
        $symbol = strtoupper(trim($symbol));
        abort_unless(in_array($symbol, self::ALLOWED, true), 404);

        $asOf = CarbonImmutable::now();
        $profile = $this->registry->for($symbol);

        $candles = $this->candles($profile->symbol, $profile->market, $profile->workingTimeframe, $asOf);
        $result = $this->liquidity->analyze($symbol, $asOf);
        $earliestVisible = $candles === [] ? 0 : $candles[0]['time'];

        return response()->json([
            'instrument' => $profile->symbol,
            'currentPrice' => $result->currentPrice ?: null,
            'candles' => $candles,
            'levels' => $this->levels($result),
            'swings' => $this->swings($symbol, $profile, $asOf, $result, $earliestVisible),
        ]);
    }

    /**
     * The swing-high (▼) / swing-low (▲) pivots that built the visible levels — re-run the
     * detectors and keep pivots that (a) fall on the visible chart and (b) sit within the
     * confluence tolerance of a displayed level. This is what makes a single level read as
     * "swing high + swing low": price topped there on one bar and bottomed there on another.
     *
     * @return array<int, array{time: int, price: float, kind: string}>
     */
    private function swings(string $symbol, LiquidityProfile $profile, CarbonImmutable $asOf, LiquidityResult $result, int $earliestVisible): array
    {
        $detection = $this->provider->getCandles(new MarketInstrument($profile->symbol, $profile->market), $asOf->subDays(30), $asOf, $profile->workingTimeframe);
        $detection = array_values(array_filter($detection, static fn (Candle $c) => $c->timestamp->lte($asOf)));
        usort($detection, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);
        if ($detection === []) {
            return [];
        }

        $inputs = (new LiquidityInputsBuilder)->build($detection, $this->chains->forInstrument($symbol, $asOf), $profile, $asOf);
        $tol = max(1.0, $inputs->atr * $profile->mergeToleranceAtr);
        $levelPrices = array_map(static fn ($z) => $z->price, $result->map->zones);

        $markers = [];
        $seen = [];
        foreach ([['high', new SwingHighDetector], ['low', new SwingLowDetector]] as [$kind, $detector]) {
            foreach ($detector->detect($inputs) as $pivot) {
                if ($pivot->formedAt === null) {
                    continue;
                }
                $t = $pivot->formedAt->getTimestamp();
                if ($t < $earliestVisible) {
                    continue; // off the visible chart
                }
                $nearLevel = false;
                foreach ($levelPrices as $lp) {
                    if (abs($pivot->price - $lp) <= $tol) {
                        $nearLevel = true;
                        break;
                    }
                }
                if (! $nearLevel) {
                    continue;
                }
                $key = $t.':'.$kind;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $markers[] = ['time' => $t, 'price' => round($pivot->price, 2), 'kind' => $kind];
            }
        }

        usort($markers, static fn ($a, $b) => $a['time'] <=> $b['time']);

        return $markers;
    }

    /**
     * Recent candles as {time, open, high, low, close} (unix seconds, ascending, unique).
     *
     * @return array<int, array{time: int, open: float, high: float, low: float, close: float}>
     */
    private function candles(string $symbol, Market $market, Timeframe $tf, CarbonImmutable $asOf): array
    {
        $candles = $this->provider->getCandles(new MarketInstrument($symbol, $market), $asOf->subDays(7), $asOf, $tf);
        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($asOf)));
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);
        $candles = array_slice($candles, -self::MAX_BARS);

        $out = [];
        $lastTime = null;
        foreach ($candles as $c) {
            $time = $c->timestamp->getTimestamp();
            if ($time === $lastTime) {
                continue; // lightweight-charts requires strictly increasing time
            }
            $lastTime = $time;
            $out[] = ['time' => $time, 'open' => (float) $c->open, 'high' => (float) $c->high, 'low' => (float) $c->low, 'close' => (float) $c->close];
        }

        return $out;
    }

    /**
     * Curated liquidity levels for the chart's horizontal lines.
     *
     * @return array<int, array{price: float, title: string, label: string, color: string, width: int, swept: bool}>
     */
    private function levels(LiquidityResult $result): array
    {
        return array_map(static function ($z): array {
            $color = $z->swept
                ? '#94a3b8'
                : match ($z->direction) {
                    ZoneDirection::Above => '#f43f5e', ZoneDirection::Below => '#10b981', default => '#f59e0b'
                };

            $sources = array_map(static fn ($s) => ucfirst(LiquidityLabels::noun($s)), $z->contributingSources);

            return [
                'price' => round($z->price, 2),
                'title' => ucfirst($z->role->value).' · '.number_format($z->price),
                'label' => implode(' + ', $sources),
                'color' => $color,
                'width' => max(1, min(3, (int) round($z->strength * 3))),
                'swept' => $z->swept,
            ];
        }, $result->map->zones);
    }
}
