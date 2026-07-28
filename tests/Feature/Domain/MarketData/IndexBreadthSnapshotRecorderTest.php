<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Models\IndexBreadthSnapshot;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
use App\Domain\MarketData\Services\IndexBreadthService;
use App\Domain\MarketData\Services\IndexBreadthSnapshotRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IndexBreadthSnapshotRecorderTest extends TestCase
{
    use RefreshDatabase;

    private function fakeBankniftyQuotes(): void
    {
        foreach (['HDFCBANK' => 5.0, 'ICICIBANK' => 2.0, 'SBIN' => -3.0] as $name => $change) {
            InstrumentMaster::create([
                'source' => 'kotak', 'exchange' => 'nse_cm', 'instrument_token' => (string) crc32($name),
                'symbol' => "{$name}-EQ", 'name' => $name,
            ]);
        }
        Http::fake(['*/quotes' => function ($request) {
            $byChange = ['HDFCBANK' => 5.0, 'ICICIBANK' => 2.0, 'SBIN' => -3.0];
            $rows = [];
            foreach ($request['instruments'] as $i) {
                $token = (string) $i['instrument_token'];
                foreach ($byChange as $name => $change) {
                    if ((string) crc32($name) === $token) {
                        $rows[] = ['token' => $token, 'exchange' => 'nse_cm', 'ltp' => 100, 'change' => $change];
                    }
                }
            }

            return Http::response(['quotes' => $rows], 200);
        }]);
    }

    private function recorder(): IndexBreadthSnapshotRecorder
    {
        $provider = new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5));

        return new IndexBreadthSnapshotRecorder(new IndexBreadthService($provider));
    }

    public function test_persists_the_current_breadth_reading(): void
    {
        $this->fakeBankniftyQuotes();

        $snapshot = $this->recorder()->snapshot('BANKNIFTY', CarbonImmutable::parse('2026-07-28 04:00:15'));

        $this->assertNotNull($snapshot);
        $this->assertSame(2, $snapshot->advances);
        $this->assertSame(1, $snapshot->declines);
        $this->assertSame(3, $snapshot->quoted);
        // Truncated to the minute, stored UTC (Phase 1/F2 discipline for every new column).
        $this->assertSame('2026-07-28 04:00:00', $snapshot->snapshot_at->format('Y-m-d H:i:s'));
    }

    public function test_is_idempotent_within_the_same_minute(): void
    {
        $this->fakeBankniftyQuotes();
        $at = CarbonImmutable::parse('2026-07-28 04:00:15');

        $this->recorder()->snapshot('BANKNIFTY', $at);
        $this->recorder()->snapshot('BANKNIFTY', $at->addSeconds(30));

        $this->assertSame(1, IndexBreadthSnapshot::where('index_key', 'BANKNIFTY')->count());
    }

    public function test_does_not_record_a_false_zero_when_nothing_is_quoted(): void
    {
        Http::fake(['*/quotes' => Http::response(['quotes' => []], 200)]);

        $snapshot = $this->recorder()->snapshot('BANKNIFTY');

        $this->assertNull($snapshot);
        $this->assertSame(0, IndexBreadthSnapshot::count());
    }
}
