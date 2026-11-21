<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\MarketData\Acquisition\Models\SyncCheckpoint;
use App\Domain\MarketData\Acquisition\Models\SyncRun;
use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Acquisition\Services\CandleSyncService;
use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\FakeCandleAcquisition;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\Support\MarketData\SeedsCollectionPolicy;
use Tests\TestCase;

/**
 * Zero-Data-Loss sprint — proves the sync backbone preserves data integrity under FAILURE, not
 * just under normal conditions. A provider failure mid-backfill must not lose committed progress
 * or corrupt the checkpoint, and the next run must resume and fill the missed window automatically.
 */
class CandleSyncResilienceTest extends TestCase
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

    private function watch(Instrument $instrument): void
    {
        $this->enableLiveBars($instrument->id);  // the policy that authorises live sync (sole authority since 5 Aug)
        WatchSetEntry::create([
            'instrument_id' => $instrument->id, 'timeframe' => 'm1', 'provider' => 'fake',
            'history_years' => 1, 'overlap_days' => 2, 'priority' => 100, 'is_active' => true,
        ]);
    }

    public function test_provider_failure_midway_preserves_committed_progress(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');
        $this->watch($instrument);
        // Succeed on chunk 1, fail on chunk 2.
        $fake = new FakeCandleAcquisition('fake', inserted: 10, failOnCall: 2);
        $this->app->instance(CandleAcquisitionRegistry::class, new CandleAcquisitionRegistry([$fake]));

        $runs = app(CandleSyncService::class)->sync(maxChunksPerEntry: 3);

        // The run is honestly recorded as failed…
        $this->assertSame('error', $runs[0]->status);
        $this->assertStringContainsString('simulated', (string) $runs[0]->error);
        $this->assertSame(10, $runs[0]->rows_inserted); // only chunk 1's data

        // …but chunk 1's progress is PRESERVED (not rolled back, not advanced past the failure).
        $cp = SyncCheckpoint::first();
        $this->assertNotNull($cp->last_synced_ts, 'committed chunk progress must survive a mid-sync failure');
        $this->assertSame('error', $cp->status);
        $this->assertCount(1, $fake->windows); // chunk 2 threw before doing work
    }

    public function test_next_run_auto_recovers_and_advances_past_the_failure(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');
        $this->watch($instrument);

        // Run 1 fails on chunk 2 → checkpoint stuck at chunk 1.
        $this->app->instance(CandleAcquisitionRegistry::class, new CandleAcquisitionRegistry([new FakeCandleAcquisition('fake', failOnCall: 2)]));
        app(CandleSyncService::class)->sync(maxChunksPerEntry: 3);
        $stuckAt = SyncCheckpoint::first()->last_synced_ts;
        $this->assertSame('error', SyncCheckpoint::first()->status);

        // Run 2 with a healthy provider → resumes from the checkpoint and advances. No manual step.
        $this->app->instance(CandleAcquisitionRegistry::class, new CandleAcquisitionRegistry([new FakeCandleAcquisition('fake')]));
        app(CandleSyncService::class)->sync(maxChunksPerEntry: 3);

        $cp = SyncCheckpoint::first();
        $this->assertTrue($cp->last_synced_ts->greaterThan($stuckAt), 'recovery must advance past the failure point');
        $this->assertSame('ok', $cp->status);
        $this->assertSame(2, SyncRun::count()); // both attempts audited (1 error, 1 ok)
        $this->assertSame(1, SyncRun::where('status', 'ok')->count());
    }
}
