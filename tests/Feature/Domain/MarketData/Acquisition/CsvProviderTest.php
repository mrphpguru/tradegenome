<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\Models\SyncCheckpoint;
use App\Domain\MarketData\Acquisition\Models\SyncRun;
use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\Acquisition\Providers\CsvCandleAcquisition;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Acquisition\Services\CandleSyncService;
use App\Domain\MarketData\Acquisition\Services\CandleWriter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\Support\MarketData\SeedsCollectionPolicy;
use Tests\TestCase;

/**
 * Provider-independence proof: a non-API CSV provider drives the UNCHANGED CandleSyncService.
 * Adding it was a registry entry + a watch_set row — no engine change.
 */
class CsvProviderTest extends TestCase
{
    use RefreshDatabase;
    use SeedsCanonicalInstrument, SeedsCollectionPolicy;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.legacy_candle_writes_enabled' => true]); // retired legacy path, tested deliberately
        $this->dir = sys_get_temp_dir().'/csvtest_'.uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function writeCsv(string $instrument, string $tf, array $rows): void
    {
        $f = fopen("{$this->dir}/{$instrument}_{$tf}.csv", 'w');
        fputcsv($f, ['ts', 'open', 'high', 'low', 'close', 'volume']);
        foreach ($rows as $r) {
            fputcsv($f, $r);
        }
        fclose($f);
    }

    private function adapter(): CsvCandleAcquisition
    {
        return new CsvCandleAcquisition(app(CandleWriter::class), $this->dir);
    }

    /**
     * Adapters FETCH; they do not persist. Persistence belongs to the canonical writer, which owns
     * the one-bar-per-instant invariant — an adapter that wrote its own facts could invent a second
     * definition of a duplicate, and a source-specific fact store is what the architecture forbids.
     */
    public function test_csv_adapter_returns_normalized_bars_in_window_and_persists_nothing(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');
        $day = CarbonImmutable::now()->subDay()->setTime(9, 15);
        $this->writeCsv('NIFTY', 'm1', [
            [$day->toDateTimeString(), 100, 101, 99, 100, 500],
            [$day->addMinute()->toDateTimeString(), 100, 102, 100, 101, 600],
        ]);

        $bars = $this->adapter()->fetch(
            $instrument->load('underlying', 'segment'),
            Granularity::M1,
            new TimeWindow($day->subHour(), $day->addHours(7), Granularity::M1),
        );

        $this->assertCount(2, $bars);
        $this->assertSame(100.0, $bars[0]->open);
        $this->assertSame(101.0, $bars[1]->close);
        $this->assertSame(0, MarketCandle::count(), 'the adapter must not write');
    }

    public function test_unchanged_engine_drives_the_csv_provider(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY');
        $yesterday = CarbonImmutable::now()->subDay()->setTime(9, 15);
        $this->writeCsv('NIFTY', 'm1', [[$yesterday->toDateTimeString(), 100, 101, 99, 100, 500]]);

        $this->enableLiveBars($instrument->id);  // the policy that authorises live sync (sole authority since 5 Aug)
        WatchSetEntry::create([
            'instrument_id' => $instrument->id, 'timeframe' => 'm1', 'provider' => 'csv',
            'history_years' => 1, 'overlap_days' => 2, 'priority' => 100, 'is_active' => true,
        ]);
        SyncCheckpoint::create([ // small recent window so the bar falls in it
            'instrument_id' => $instrument->id, 'timeframe' => 'm1', 'provider' => 'csv',
            'last_synced_ts' => CarbonImmutable::now()->subDay(), 'status' => 'ok',
        ]);

        // Register ONLY the csv adapter; the engine resolves it by key and runs — untouched.
        $this->app->instance(CandleAcquisitionRegistry::class, new CandleAcquisitionRegistry([$this->adapter()]));

        $runs = app(CandleSyncService::class)->sync();

        $this->assertSame('csv', $runs[0]->provider);
        $this->assertSame('ok', $runs[0]->status);
        $this->assertSame(1, $runs[0]->rows_inserted);
        $this->assertSame(1, MarketCandle::where('instrument', 'NIFTY')->where('source', 'csv')->count());  // the retired lane's store (TODO G12)
        $this->assertSame(1, SyncRun::where('provider', 'csv')->count());
    }
}
