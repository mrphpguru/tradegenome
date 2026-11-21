<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\MarketData\Acquisition\Models\SyncCheckpoint;
use App\Domain\MarketData\Acquisition\Models\SyncRun;
use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Acquisition\Services\CandleSyncService;
use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\FakeCandleAcquisition;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\Support\MarketData\SeedsCollectionPolicy;
use Tests\TestCase;

/**
 * The Acquisition engine (synchronization backbone): watch_set → checkpoint-driven window →
 * provider adapter → checkpoint advance → sync_run. Validated with a fake adapter so the
 * orchestration is deterministic and provider-independent.
 */
class CandleSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * These tests exercise the RETIRED legacy market_candles pipeline, which LegacyCandleWriteGuard
     * blocks by default. Opting in explicitly keeps the coverage honest: the code still exists, so
     * it stays tested, but nothing here can pass by accident once the path is deleted.
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.legacy_candle_writes_enabled' => true]);
    }
    use SeedsCanonicalInstrument, SeedsCollectionPolicy;

    private function bindFake(FakeCandleAcquisition $fake): void
    {
        $this->app->instance(CandleAcquisitionRegistry::class, new CandleAcquisitionRegistry([$fake]));
    }

    private function watch(Instrument $instrument, string $provider = 'fake', int $years = 1): WatchSetEntry
    {
        $this->enableLiveBars($instrument->id);  // the policy that authorises live sync (sole authority since 5 Aug)
        return WatchSetEntry::create([
            'instrument_id' => $instrument->id, 'timeframe' => 'm1', 'provider' => $provider,
            'history_years' => $years, 'overlap_days' => 2, 'priority' => 100, 'is_active' => true,
        ]);
    }

    public function test_first_run_backfills_creates_checkpoint_and_records_run(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');
        $this->watch($instrument);
        $fake = new FakeCandleAcquisition('fake', inserted: 10);
        $this->bindFake($fake);

        $runs = app(CandleSyncService::class)->sync(maxChunksPerEntry: 3);

        $this->assertCount(1, $runs);
        $this->assertSame('backfill', $runs[0]->kind);
        $this->assertSame('ok', $runs[0]->status);
        $this->assertSame(30, $runs[0]->rows_inserted);     // 3 chunks × 10
        $this->assertCount(3, $fake->windows);              // bounded to maxChunks

        $cp = SyncCheckpoint::first();
        $this->assertNotNull($cp->last_synced_ts);
        $this->assertNotNull($cp->backfilled_from);
        $this->assertSame('ok', $cp->status);
        $this->assertSame(1, SyncRun::count());
    }

    public function test_resume_advances_the_checkpoint_across_runs(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');
        $this->watch($instrument, years: 2);
        $this->bindFake(new FakeCandleAcquisition('fake'));

        app(CandleSyncService::class)->sync(maxChunksPerEntry: 2);
        $after1 = SyncCheckpoint::first()->last_synced_ts;

        app(CandleSyncService::class)->sync(maxChunksPerEntry: 2);
        $after2 = SyncCheckpoint::first()->last_synced_ts;

        $this->assertTrue($after2->greaterThan($after1), 'checkpoint should advance on the next run');
        $this->assertSame(2, SyncRun::count()); // every attempt audited
    }

    public function test_caught_up_checkpoint_does_a_small_daily_sync(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');
        $this->watch($instrument);
        SyncCheckpoint::create([
            'instrument_id' => $instrument->id, 'timeframe' => 'm1', 'provider' => 'fake',
            'last_synced_ts' => CarbonImmutable::now()->subDay(), 'status' => 'ok',
        ]);
        $fake = new FakeCandleAcquisition('fake');
        $this->bindFake($fake);

        $runs = app(CandleSyncService::class)->sync(maxChunksPerEntry: 6);

        $this->assertSame('daily', $runs[0]->kind);
        $this->assertCount(1, $fake->windows); // ~3-day window → one chunk
    }

    public function test_unknown_provider_is_recorded_as_an_error_not_a_crash(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');
        $this->watch($instrument, provider: 'nope');
        $this->bindFake(new FakeCandleAcquisition('fake')); // registry has 'fake', not 'nope'

        $runs = app(CandleSyncService::class)->sync();

        $this->assertSame('error', $runs[0]->status);
        $this->assertStringContainsString('no adapter', $runs[0]->error);
        $this->assertNull(SyncCheckpoint::first()?->last_synced_ts);
    }

    public function test_audit_distinguishes_inserted_from_duplicates(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');
        $this->watch($instrument);
        $this->bindFake(new FakeCandleAcquisition('fake', inserted: 10));
        $first = app(CandleSyncService::class)->sync(maxChunksPerEntry: 2);
        $this->assertSame(20, $first[0]->rows_inserted);   // 2 chunks × 10 new bars

        // The same windows again (checkpoint rewound): every bar is already stored — duplicates, not inserts.
        SyncCheckpoint::query()->delete();
        $this->bindFake(new FakeCandleAcquisition('fake', inserted: 10));
        $runs = app(CandleSyncService::class)->sync(maxChunksPerEntry: 2);

        $this->assertSame(0, $runs[0]->rows_inserted);
        $this->assertSame(20, $runs[0]->duplicates);
    }
}
