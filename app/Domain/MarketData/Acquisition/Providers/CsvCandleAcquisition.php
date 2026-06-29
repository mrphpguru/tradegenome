<?php

namespace App\Domain\MarketData\Acquisition\Providers;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Acquisition\DTOs\SyncCounts;
use App\Domain\MarketData\Acquisition\Services\CandleWriter;
use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;

/**
 * CSV file provider — proves provider-independence with a non-API source. Reads candles from a
 * conventionally-named CSV ({INSTRUMENT}_{timeframe}.csv with header ts,open,high,low,close,volume
 * and ts as 'Y-m-d H:i:s'), filters to the requested window, and persists through the shared
 * {@see CandleWriter}. Plugs into the unchanged sync engine purely via the registry + a watch_set
 * row (provider='csv').
 */
final class CsvCandleAcquisition implements CandleAcquisition
{
    public function __construct(
        private readonly CandleWriter $writer,
        private readonly string $basePath,
    ) {}

    public function provider(): string
    {
        return 'csv';
    }

    public function supports(Instrument $instrument, Granularity $granularity): bool
    {
        return is_file($this->path($instrument, $granularity));
    }

    public function acquire(Instrument $instrument, Granularity $granularity, TimeWindow $window): SyncCounts
    {
        $path = $this->path($instrument, $granularity);
        if (! is_file($path)) {
            return SyncCounts::zero();
        }

        $bars = [];
        foreach ($this->rows($path) as $row) {
            $ts = CarbonImmutable::parse($row['ts']);
            if ($ts->lessThan($window->from) || $ts->greaterThan($window->to)) {
                continue;
            }
            $bars[] = new Bar(
                ts: $ts,
                open: (float) $row['open'], high: (float) $row['high'],
                low: (float) $row['low'], close: (float) $row['close'],
                volume: isset($row['volume']) && $row['volume'] !== '' ? (float) $row['volume'] : null,
                oi: isset($row['oi']) && $row['oi'] !== '' ? (float) $row['oi'] : null,
            );
        }

        return $bars === [] ? SyncCounts::zero() : $this->writer->write($instrument, $granularity, DataSource::Csv, $bars);
    }

    private function path(Instrument $instrument, Granularity $granularity): string
    {
        $symbol = strtoupper((string) ($instrument->underlying?->symbol ?? $instrument->symbol));

        return rtrim($this->basePath, '/\\').DIRECTORY_SEPARATOR."{$symbol}_{$granularity->value}.csv";
    }

    /** @return iterable<array<string,string>> header-keyed rows */
    private function rows(string $path): iterable
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return;
        }
        try {
            $header = fgetcsv($handle);
            if ($header === false) {
                return;
            }
            $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header);
            while (($cols = fgetcsv($handle)) !== false) {
                if ($cols === [null] || $cols === false) {
                    continue;
                }
                yield array_combine($header, array_pad($cols, count($header), ''));
            }
        } finally {
            fclose($handle);
        }
    }
}
