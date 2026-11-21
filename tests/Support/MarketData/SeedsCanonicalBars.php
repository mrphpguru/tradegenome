<?php

namespace Tests\Support\MarketData;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Seeds bars where the product reads them: `instrument_bars` (the canonical store) for a canonical instrument.
 *
 * Tests written before the canonical cutover seeded the legacy `market_candles` store, which is now write-blocked
 * (LegacyCandleWriteGuard) and never read outside its debug mode, so their readers found nothing. Idempotent per
 * (instrument, granularity, time): a repeated call overwrites the bar.
 */
trait SeedsCanonicalBars
{
    use SeedsCanonicalInstrument;

    protected function canonicalBar(
        string $symbol,
        string $granularity,
        string $tsUtc,
        float $open,
        float $high,
        float $low,
        float $close,
        ?float $volume = 1,
        ?float $openInterest = null,
        string $provider = 'smartapi',
    ): void {
        $instrument = $this->seedCanonicalInstrument($symbol);
        DB::table('instrument_bars')->updateOrInsert(
            ['instrument_id' => $instrument->id, 'granularity' => $granularity, 'ts_utc' => $tsUtc],
            ['open' => $open, 'high' => $high, 'low' => $low, 'close' => $close, 'volume' => $volume,
                'open_interest' => $openInterest, 'provider' => $provider, 'grade' => 0, 'revision' => 0,
                'created_at' => now(), 'updated_at' => now()],
        );
    }

    /**
     * A row in the legacy `market_candles` shape (instrument, granularity, ts, OHLC, volume, oi), written to the
     * canonical store at the same clock time: these tests compare bar times with deploy / trade times written on one
     * clock, as the legacy reader did, so the time is copied, not converted.
     *
     * @param  array<string, mixed>  $row
     */
    protected function canonicalBarFromLegacyRow(array $row): void
    {
        $ts = $row['ts'] instanceof \DateTimeInterface ? CarbonImmutable::instance($row['ts'])->format('Y-m-d H:i:s') : (string) $row['ts'];
        $this->canonicalBar((string) $row['instrument'], (string) $row['granularity'], $ts, (float) $row['open'],
            (float) $row['high'], (float) $row['low'], (float) $row['close'],
            isset($row['volume']) ? (float) $row['volume'] : null, isset($row['oi']) ? (float) $row['oi'] : null);
    }
}
