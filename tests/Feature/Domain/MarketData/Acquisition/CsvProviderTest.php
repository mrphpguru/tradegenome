<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Providers\CsvCandleAcquisition;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * Provider-independence proof: a non-API CSV provider returns normalized bars through the same adapter port.
 * Adding it was a registry entry + a watch_set row — no engine change.
 */
class CsvProviderTest extends TestCase
{
    use RefreshDatabase;
    use SeedsCanonicalInstrument;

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
        return new CsvCandleAcquisition($this->dir);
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
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('instrument_bars')->count(), 'the adapter must not write');
    }

}
