<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstrumentIdentityTest extends TestCase
{
    use RefreshDatabase;

    private InstrumentRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = app(InstrumentRegistry::class);
    }

    public function test_canonical_key_shapes_per_kind(): void
    {
        $this->assertSame('NSE_IDX|NIFTY|spot', $this->registry->canonicalKey('NSE_IDX', 'NIFTY', Instrument::KIND_INDEX));
        $this->assertSame('MCX_FUT|CRUDEOIL|continuous', $this->registry->canonicalKey('MCX_FUT', 'CRUDEOIL', Instrument::KIND_CONTINUOUS_FUTURE));
        $this->assertSame('MCX_FUT|CRUDEOIL|2026-07-20', $this->registry->canonicalKey('MCX_FUT', 'CRUDEOIL', Instrument::KIND_FUTURE, '2026-07-20'));
    }

    public function test_legacy_storage_key_maps_each_kind_to_the_candle_store(): void
    {
        $segment = $this->segment('MCX_FUT', 'MCX');
        $underlying = Underlying::create([
            'exchange_segment_id' => $segment->id, 'symbol' => 'CRUDEOIL', 'asset_class' => 'commodity',
        ]);

        $index = $this->instrument($segment, null, Instrument::KIND_INDEX, 'NIFTY', 'NSE_IDX|NIFTY|spot');
        $continuous = $this->instrument($segment, $underlying, Instrument::KIND_CONTINUOUS_FUTURE, 'CRUDEOIL!1', 'MCX_FUT|CRUDEOIL|continuous');
        $future = $this->instrument($segment, $underlying, Instrument::KIND_FUTURE, 'CRUDEOIL20JUL26FUT', 'MCX_FUT|CRUDEOIL|2026-07-20', '2026-07-20');

        // index/spot → exact '' contract filter
        $this->assertSame(['instrument' => 'NIFTY', 'contract_expiry' => ''], $this->registry->legacyStorageKey($index->fresh()));
        // continuous → null (no contract filter: reads the series as stored; P2 relabels to 'front')
        $this->assertSame(['instrument' => 'CRUDEOIL', 'contract_expiry' => null], $this->registry->legacyStorageKey($continuous->fresh()->load('underlying')));
        // dated future → its real expiry
        $this->assertSame(['instrument' => 'CRUDEOIL', 'contract_expiry' => '2026-07-20'], $this->registry->legacyStorageKey($future->fresh()->load('underlying')));
    }

    public function test_ensure_is_idempotent_on_canonical_key(): void
    {
        $segment = $this->segment('NSE_IDX', 'NSE');
        $a = $this->registry->ensure('NSE_IDX|NIFTY|spot', ['exchange_segment_id' => $segment->id, 'kind' => 'index', 'symbol' => 'NIFTY']);
        $b = $this->registry->ensure('NSE_IDX|NIFTY|spot', ['exchange_segment_id' => $segment->id, 'kind' => 'index', 'symbol' => 'NIFTY']);

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, Instrument::where('canonical_key', 'NSE_IDX|NIFTY|spot')->count());
    }

    private function segment(string $code, string $exchangeCode): ExchangeSegment
    {
        $exchange = Exchange::create(['code' => $exchangeCode, 'name' => $exchangeCode]);

        return ExchangeSegment::create([
            'exchange_id' => $exchange->id, 'code' => $code, 'name' => $code, 'kind' => 'index',
            'session_open' => '09:15:00', 'session_close' => '15:30:00',
        ]);
    }

    private function instrument(ExchangeSegment $segment, ?Underlying $underlying, string $kind, string $symbol, string $key, ?string $expiry = null): Instrument
    {
        return Instrument::create([
            'underlying_id' => $underlying?->id, 'exchange_segment_id' => $segment->id, 'kind' => $kind,
            'symbol' => $symbol, 'canonical_key' => $key, 'expiry_date' => $expiry,
        ]);
    }
}
