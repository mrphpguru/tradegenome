<?php

namespace Tests\Feature\Domain\MarketData\Ingestion;

use App\Domain\Dataset\Models\MarketCandle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CandleIngestEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.ingest.secret' => 'test-secret']);
    }

    private function candle(array $over = []): array
    {
        return array_merge([
            'instrument' => 'NIFTY', 'exchange' => 'nse_idx', 'granularity' => 'm1',
            'contract_expiry' => '', 'ts' => '2026-07-06T09:15:00+00:00',
            'open' => 100, 'high' => 105, 'low' => 98, 'close' => 102, 'volume' => 500, 'oi' => 10,
        ], $over);
    }

    private function send(array $candles, ?string $key = 'test-secret')
    {
        return $this->withHeaders($key ? ['X-Ingest-Key' => $key] : [])
            ->postJson('/internal/market-data/candles', ['candles' => $candles]);
    }

    public function test_valid_candle_is_written_canonically_and_acked(): void
    {
        $res = $this->send([$this->candle()]);

        $res->assertOk()->assertJsonPath('acked.0', 'NIFTY|m1|2026-07-06T09:15:00+00:00');
        $res->assertJsonPath('rejected', []);
        $this->assertSame(1, MarketCandle::where('instrument', 'NIFTY')->count());
        $row = MarketCandle::first();
        $this->assertSame('kotak_live', $row->source);   // provenance stamped
        $this->assertSame('102.0000', $row->close);
    }

    public function test_redelivery_is_idempotent_no_duplicate_row(): void
    {
        $this->send([$this->candle()])->assertOk();
        $this->send([$this->candle(['close' => 103])])->assertOk()   // same identity, updated value
            ->assertJsonPath('acked.0', 'NIFTY|m1|2026-07-06T09:15:00+00:00');

        $this->assertSame(1, MarketCandle::where('instrument', 'NIFTY')->count());  // still ONE row
        $this->assertSame('103.0000', MarketCandle::first()->close);
    }

    public function test_corrupt_candle_is_rejected_and_not_written(): void
    {
        $res = $this->send([$this->candle(['high' => 90, 'low' => 95])]);  // high < low

        $res->assertOk()->assertJsonPath('acked', []);
        $res->assertJsonPath('rejected.0.identity', 'NIFTY|m1|2026-07-06T09:15:00+00:00');
        $this->assertContains('high_below_low', $res->json('rejected.0.violations'));
        $this->assertSame(0, MarketCandle::count());
    }

    public function test_batch_acks_valid_and_rejects_invalid_together(): void
    {
        $res = $this->send([
            $this->candle(),
            $this->candle(['instrument' => 'BANKNIFTY', 'ts' => '2026-07-06T09:15:00+00:00', 'high' => 1, 'low' => 9]),
        ]);

        $res->assertOk();
        $this->assertCount(1, $res->json('acked'));
        $this->assertCount(1, $res->json('rejected'));
        $this->assertSame(1, MarketCandle::count());
    }

    public function test_missing_or_wrong_secret_is_unauthorized(): void
    {
        $this->send([$this->candle()], key: null)->assertUnauthorized();
        $this->send([$this->candle()], key: 'wrong')->assertUnauthorized();
        $this->assertSame(0, MarketCandle::count());
    }
}
