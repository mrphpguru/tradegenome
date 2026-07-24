<?php

namespace App\Domain\Forex\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Forex\Models\ForexCandle;
use App\Domain\Forex\Providers\TwelveDataForexProvider;
use Carbon\CarbonImmutable;

/**
 * The single writer of `forex_candles`. Fetches bars from TwelveData and idempotently upserts them
 * on the same identity key as the Indian warehouse (instrument, granularity, source, expiry, ts),
 * so re-running a window — a backfill or the 5-min incremental — never duplicates. Facts only.
 */
final class ForexCandleSync
{
    public function __construct(private readonly TwelveDataForexProvider $provider) {}

    /** @return int bars upserted */
    public function sync(string $symbol, string $instrument, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $count = 0;
        foreach ($this->provider->candles($symbol, (string) config('forex.interval'), $from, $to) as $bar) {
            /** @var Bar $bar */
            ForexCandle::updateOrCreate(
                [
                    'instrument'      => $instrument,
                    'granularity'     => (string) config('forex.granularity'),
                    'source'          => (string) config('forex.source'),
                    'contract_expiry' => '',
                    'ts'              => $bar->ts,
                ],
                [
                    'segment' => (string) config('forex.segment'),
                    'open'    => $bar->open,
                    'high'    => $bar->high,
                    'low'     => $bar->low,
                    'close'   => $bar->close,
                    'volume'  => $bar->volume,
                    'oi'      => $bar->oi,
                ],
            );
            $count++;
        }

        return $count;
    }
}
