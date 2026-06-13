<?php

namespace App\Domain\Dataset\Readers;

use App\Domain\Dataset\Contracts\DatasetReader;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\DatasetSeries;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Models\MarketCandle;
use Carbon\CarbonImmutable;

/**
 * Maps stored historical candles (market_candles) into Bar DTOs (Dataset Explorer,
 * Phase 5). A **boring** reader: pure projection of persisted OHLCV bars, ordered by
 * timestamp — no resampling, no roll, no indicators (Reader Rule). Filters by the
 * query's granularity + (optional) source; contract selection/continuous stitching is
 * a deferred concern, so it returns the stored series as-is.
 */
final class CandleReader implements DatasetReader
{
    public function kind(): DatasetKind
    {
        return DatasetKind::Candle;
    }

    public function read(DatasetQuery $query): DatasetSeries
    {
        $rows = MarketCandle::query()
            ->where('instrument', $query->instrument)
            ->where('granularity', $query->granularity()->value)
            ->when($query->source, fn ($q) => $q->where('source', $query->source->value))
            ->when($query->contractExpiry !== null, fn ($q) => $q->where('contract_expiry', $query->contractExpiry))
            ->whereBetween('ts', [$query->window->from, $query->window->to])
            ->orderBy('ts')
            ->get();

        $points = $rows->map(fn (MarketCandle $c) => new Bar(
            ts: CarbonImmutable::parse($c->ts),
            open: (float) $c->open,
            high: (float) $c->high,
            low: (float) $c->low,
            close: (float) $c->close,
            volume: $c->volume !== null ? (float) $c->volume : null,
            oi: $c->oi !== null ? (float) $c->oi : null,
        ))->all();

        $source = $query->source ?? ($rows->isNotEmpty()
            ? DataSource::from($rows->first()->source)
            : DataSource::SmartApiHistorical);

        return new DatasetSeries(
            id: new DatasetId($query->kind, $query->instrument, $source, $query->granularity()),
            points: $points,
        );
    }
}
