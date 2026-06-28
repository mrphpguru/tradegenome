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

        $direct = $this->coverageFor($instrument, $granularity);
        if ($direct !== null) {
            return $direct;
        }

        // Intraday timeframes are resampled from the 1-min base, so fall back to 1-min coverage —
        // an m5 (or any N-min) strategy is runnable whenever the 1-min source exists.
        if ($granularity !== Granularity::M1 && $granularity->barLengthMinutes() !== null) {
            return $this->coverageFor($instrument, Granularity::M1);
        }

        return null;
    }

    /** @return array{points:int,completeness:float,start:?string,end:?string}|null */
    private function coverageFor(string $instrument, Granularity $granularity): ?array
    {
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
