<?php

namespace App\Http\Controllers;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Services\CandleResampler;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * Visual-validation feed (docs/smc-engine-clasic/22, 27 validation phase). Serves recent candles for
 * a (symbol, timeframe) plus every stored structure fact rendered for the overlay — swings/BOS/CHoCH/
 * mitigation as markers, FVG and order blocks as zones — so a human can eyeball whether the engine
 * detected real structure. Read-only; facts are placed by their timestamps, not recomputed.
 */
final class StructureChartController extends Controller
{
    private const MAX_BARS = 900;

    public function __invoke(string $symbol, string $timeframe, DatasetGateway $gateway, CandleResampler $resampler): JsonResponse
    {
        $symbol = strtoupper($symbol);
        $granularity = Granularity::tryFrom($timeframe);
        $minutes = $granularity?->barLengthMinutes();
        if ($minutes === null) {
            return response()->json(['symbol' => $symbol, 'timeframe' => $timeframe, 'candles' => [], 'markers' => [], 'zones' => []]);
        }

        // The canonical store holds 1-minute bars; a coarser frame is built from them (CandleResampler), as the
        // forward tests do. Read back about two NSE sessions per bar-length's worth of MAX_BARS, within 5–120 days.
        $now = CarbonImmutable::now('UTC');
        $days = max(5, min(120, intdiv($minutes * self::MAX_BARS, 375) * 2 + 3));
        $base = $gateway->read(new DatasetQuery(DatasetKind::Candle, $symbol, new TimeWindow($now->subDays($days), $now, Granularity::M1)))->points;
        $candles = collect(array_slice($resampler->resample($base, $minutes), -self::MAX_BARS))
            ->map(fn ($b) => (object) ['ts' => $b->ts, 'open' => $b->open, 'high' => $b->high, 'low' => $b->low, 'close' => $b->close])
            ->values();

        if ($candles->isEmpty()) {
            return response()->json(['symbol' => $symbol, 'timeframe' => $timeframe, 'candles' => [], 'markers' => [], 'zones' => []]);
        }

        $fromTs = $candles->first()->ts->toDateTimeString();
        $facts = StructureFact::query()
            ->where('symbol', $symbol)->where('timeframe', $timeframe)
            ->where('formed_at_ts', '>=', $fromTs)
            ->orderBy('formed_at_ts')
            ->get();

        // lifecycle end time per parent fact (fill / mitigation / invalidation), for zone extents.
        $lifecycleEnd = $facts
            ->whereNotNull('lifecycle_of')
            ->groupBy('lifecycle_of')
            ->map(fn ($g) => $g->min('formed_at_ts'));
        $lastTime = $candles->last()->ts->getTimestamp();

        $candleData = [];
        $seen = null;
        foreach ($candles as $c) {
            $t = $c->ts->getTimestamp();
            if ($t === $seen) {
                continue;
            }
            $seen = $t;
            $candleData[] = ['time' => $t, 'open' => (float) $c->open, 'high' => (float) $c->high, 'low' => (float) $c->low, 'close' => (float) $c->close];
        }

        $markers = [];
        $zones = [];
        foreach ($facts as $f) {
            $t = $f->formed_at_ts?->getTimestamp() ?? CarbonImmutable::parse($f->formed_at_ts)->getTimestamp();
            $bull = ($f->direction?->value ?? null) === 'bullish';

            match ($f->fact_type->value) {
                'swing.high' => $markers[] = $this->marker($t, 'aboveBar', 'arrowDown', ($f->attributes['scope'] ?? '') === 'external' ? '#f59e0b' : '#94a3b8', ''),
                'swing.low' => $markers[] = $this->marker($t, 'belowBar', 'arrowUp', ($f->attributes['scope'] ?? '') === 'external' ? '#f59e0b' : '#94a3b8', ''),
                'structure.bos' => $markers[] = $this->marker($t, $bull ? 'belowBar' : 'aboveBar', $bull ? 'arrowUp' : 'arrowDown', $bull ? '#22c55e' : '#ef4444', 'BOS'),
                'structure.choch' => $markers[] = $this->marker($t, $bull ? 'belowBar' : 'aboveBar', 'circle', '#a855f7', 'CHoCH'),
                'orderflow.mitigation' => $markers[] = $this->marker($t, 'aboveBar', 'circle', '#0ea5e9', 'mit'),
                'orderflow.invalidation' => $markers[] = $this->marker($t, 'aboveBar', 'circle', '#64748b', 'inv'),
                'imbalance.fill' => null,
                'imbalance.fvg' => $zones[] = $this->zone($t, $lifecycleEnd[$f->fact_id] ?? null, $lastTime, $f, $bull ? 'rgba(34,197,94,0.14)' : 'rgba(239,68,68,0.14)', 'FVG'),
                'orderflow.order_block' => $zones[] = $this->zone($t, $lifecycleEnd[$f->fact_id] ?? null, $lastTime, $f, $bull ? 'rgba(14,165,233,0.16)' : 'rgba(244,63,94,0.16)', 'OB'),
                default => null,
            };
        }

        return response()->json([
            'symbol' => $symbol, 'timeframe' => $timeframe,
            'candles' => $candleData,
            'markers' => collect($markers)->filter()->sortBy('time')->values(),
            'zones' => collect($zones)->filter()->values(),
        ]);
    }

    private function marker(int $time, string $position, string $shape, string $color, string $text): array
    {
        return ['time' => $time, 'position' => $position, 'shape' => $shape, 'color' => $color, 'text' => $text];
    }

    private function zone(int $from, ?string $endTs, int $lastTime, StructureFact $f, string $color, string $label): array
    {
        $to = $endTs !== null ? CarbonImmutable::parse($endTs)->getTimestamp() : $lastTime;
        $v = $f->price_ref['values'] ?? [];

        return ['from' => $from, 'to' => max($to, $from), 'top' => (float) ($v['top'] ?? 0), 'bottom' => (float) ($v['bottom'] ?? 0), 'color' => $color, 'label' => $label];
    }
}
