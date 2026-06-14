<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use Carbon\CarbonImmutable;

/**
 * Reports candle coverage for a strategy's scope (Validation context, Strategy Lab). Computed
 * live from storage by the coverage scanner via the DatasetGateway — using the source the
 * Mode-A pipeline actually reads (`SmartApiHistorical`) over a wide window; completeness is
 * density within observed sessions, so the window breadth doesn't distort it. Returns null
 * when no candles exist for the scope.
 */
final class StrategyCoverageProbe
{
    public function __construct(private readonly DatasetGateway $gateway) {}

    /** @return array{points:int,completeness:float,start:?string,end:?string}|null */
    public function probe(string $instrument, Granularity $granularity): ?array
    {
        if ($instrument === '') {
            return null;
        }

        $window = new TimeWindow(CarbonImmutable::parse('2015-01-01'), CarbonImmutable::now()->addDay(), $granularity);
        $coverage = $this->gateway->coverage(
            new DatasetId(DatasetKind::Candle, $instrument, DataSource::SmartApiHistorical, $granularity),
            $window,
        );
        if ($coverage->isEmpty()) {
            return null;
        }

        return [
            'points' => $coverage->actualPoints,
            'completeness' => $coverage->completeness,
            'start' => $coverage->start?->toDateString(),
            'end' => $coverage->end?->toDateString(),
        ];
    }
}
