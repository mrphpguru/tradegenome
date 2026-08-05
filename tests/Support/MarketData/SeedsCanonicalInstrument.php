<?php

namespace Tests\Support\MarketData;

use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\CanonicalKeyBuilder;

/**
 * Seeds a canonical Instrument (Exchange → ExchangeSegment → Underlying → Instrument) so a
 * test that stores candles by symbol string can be read through the canonical
 * MarketDataRepository door. Idempotent — safe to call once per instrument under test.
 */
trait SeedsCanonicalInstrument
{
    protected function seedCanonicalInstrument(
        string $symbol = 'NIFTY',
        string $kind = Instrument::KIND_INDEX,
        string $segmentCode = 'NSE_IDX',
        string $exchangeCode = 'NSE',
        string $assetClass = 'index',
    ): Instrument {
        $exchange = Exchange::firstOrCreate(['code' => $exchangeCode], ['name' => $exchangeCode]);
        $segment = ExchangeSegment::firstOrCreate(
            ['code' => $segmentCode],
            ['exchange_id' => $exchange->id, 'name' => $segmentCode, 'kind' => 'index',
                'session_open' => '09:15:00', 'session_close' => '15:30:00'],
        );
        $underlying = Underlying::firstOrCreate(
            ['exchange_segment_id' => $segment->id, 'symbol' => $symbol],
            ['asset_class' => $assetClass],
        );
        $instSymbol = $kind === Instrument::KIND_CONTINUOUS_FUTURE ? $symbol.'!1' : $symbol;
        $key = app(CanonicalKeyBuilder::class)->forKind(
            app(CanonicalKeyBuilder::class)->venueFromSegment($segmentCode),
            $symbol,
            $kind,
        );

        return Instrument::firstOrCreate(
            ['canonical_key' => $key],
            ['underlying_id' => $underlying->id, 'exchange_segment_id' => $segment->id,
                'kind' => $kind, 'symbol' => $instSymbol],
        );
    }
}
