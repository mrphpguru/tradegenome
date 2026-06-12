<?php

namespace App\Domain\Dataset\Readers;

use App\Domain\Dataset\Contracts\DatasetReader;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\DatasetSeries;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;

/**
 * Maps the front-future reference recorded on each capture (MD-2) into Bar DTOs
 * (Dataset Explorer, Phase 3). A **boring** reader: each capture is a single price
 * snapshot, normalized into a degenerate bar (o=h=l=c=future_ref, oi=future_oi). It is
 * NOT a true aggregated candle — those come from the candle store (Phase 5). No
 * computation, no inference (Reader Rule).
 */
final class FutureReader implements DatasetReader
{
    public function kind(): DatasetKind
    {
        return DatasetKind::Future;
    }

    public function read(DatasetQuery $query): DatasetSeries
    {
        $sourceFilter = $this->captureSource($query->source);

        $rows = OptionChainCapture::query()
            ->where('underlying', $query->instrument)
            ->whereNotNull('future_ref')
            ->when($sourceFilter, fn ($q) => $q->where('source', $sourceFilter))
            ->whereBetween('captured_at', [$query->window->from, $query->window->to])
            ->orderBy('captured_at')
            ->get(['captured_at', 'future_ref', 'future_oi', 'source']);

        $points = $rows->map(function (OptionChainCapture $c) {
            $price = (float) $c->future_ref;

            return new Bar(
                ts: CarbonImmutable::parse($c->captured_at),
                open: $price,
                high: $price,
                low: $price,
                close: $price,
                volume: null,
                oi: $c->future_oi !== null ? (float) $c->future_oi : null,
            );
        })->all();

        $source = $query->source ?? ($rows->isNotEmpty()
            ? DataSource::fromCaptureSource($rows->first()->source)
            : DataSource::Derived);

        return new DatasetSeries(
            id: new DatasetId($query->kind, $query->instrument, $source, $query->granularity()),
            points: $points,
        );
    }

    private function captureSource(?DataSource $source): ?string
    {
        return match ($source) {
            DataSource::KotakLive => 'kotak',
            DataSource::Bhavcopy  => 'bhavcopy',
            DataSource::Seed      => 'seed',
            default               => null,
        };
    }
}
