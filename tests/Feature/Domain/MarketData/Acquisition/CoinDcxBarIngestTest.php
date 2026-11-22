<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\MarketData\Acquisition\Services\CoinDcxBarIngest;
use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** CoinDCX history into the one store (docs/api-work/14 P3): Sentinel's precedence kept, values exact. */
class CoinDcxBarIngestTest extends TestCase
{
    use RefreshDatabase;

    private const T = 1763769600000; // 2025-11-22 00:00 UTC

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('marketdata:onboard-coindcx')->assertSuccessful();
        Schema::create('sentinel_raw_candles', function (Blueprint $t) {  // Sentinel's own table (pre-dates SC-1 R7)
            $t->id();
            $t->string('pair', 32);
            $t->string('resolution', 8);
            $t->unsignedBigInteger('open_ms');
            foreach (['open', 'high', 'low', 'close'] as $c) {
                $t->decimal($c, 18, 6);
            }
            $t->decimal('volume', 24, 6)->nullable();
        });
    }

    private function gold(): Instrument
    {
        return Instrument::query()->where('canonical_key', 'COINDCX:XAUUSDT:PERP')->firstOrFail();
    }

    private function archive(int $minute, string $close, ?string $volume = '12.345'): void
    {
        DB::table('sentinel_raw_candles')->insert(['pair' => 'B-XAU_USDT', 'resolution' => '1', 'open_ms' => self::T + $minute * 60000,
            'open' => '4000.10', 'high' => '4001.20', 'low' => '3999.90', 'close' => $close, 'volume' => $volume]);
    }

    private function recording(int $minute, string $close): array
    {
        return ['record' => 'bar', 'instrument_id' => $this->gold()->id, 'granularity' => 'm1',
            'open_time' => gmdate('Y-m-d\TH:i:s', intdiv(self::T, 1000) + $minute * 60).'.000+00:00',
            'open' => '4000.10', 'high' => '4001.20', 'low' => '3999.90', 'close' => $close, 'volume' => '12.345',
            'open_interest' => null, 'provider' => 'coindcx', 'received_at' => '2025-11-22T00:05:00.000+00:00', 'state' => 'final', 'revision' => 0];
    }

    public function test_the_recording_wins_over_a_different_archive_copy_and_values_stay_exact(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'rec');
        file_put_contents($file, json_encode($this->recording(1, '4000.55'))."\n".json_encode($this->recording(2, '4000.60'))."\n");
        $this->archive(0, '4000.50');                 // only in the archive
        $this->archive(1, '4000.99');                 // the archive disagrees with the recording
        $this->archive(2, '4000.60');                 // the archive agrees

        $this->artisan('marketdata:import-coindcx-history', ['--recordings' => $file])->assertSuccessful();
        $this->artisan('marketdata:import-coindcx-history', ['--recordings' => $file])->assertSuccessful(); // idempotent

        $bars = DB::table('instrument_bars')->where('instrument_id', $this->gold()->id)->orderBy('ts_utc')->get();
        $this->assertSame(['4000.500000', '4000.550000', '4000.600000'], $bars->pluck('close')->map(fn ($v) => bcadd((string) $v, '0', 6))->all());
        $this->assertSame('12.345000', bcadd((string) $bars[0]->volume, '0', 6));  // a fractional volume is not truncated
        $this->assertSame(['coindcx'], $bars->pluck('provider')->unique()->values()->all());

        $conflicts = json_decode((string) file_get_contents(storage_path('logs/coindcx-import-conflicts.json')), true);
        $this->assertCount(1, $conflicts);                    // the one archive copy that differs, never written
        $this->assertStringContainsString('2025-11-22 00:01:00', $conflicts[0]['minute']);
        unlink($file);
    }

    public function test_the_instruments_come_from_the_venue_contract(): void
    {
        $pairs = array_keys(app(CoinDcxBarIngest::class)->instruments());
        $this->assertSame(['B-XAU_USDT', 'B-XAG_USDT', 'B-CL_USDT', 'B-NATGAS_USDT', 'B-BTC_USDT', 'B-ETH_USDT'], $pairs);
    }

    public function test_the_bus_is_read_from_where_the_last_run_stopped(): void
    {
        if (! class_exists(\Redis::class)) {
            $this->markTestSkipped('phpredis not installed');
        }
        $poll = fn (int $minute, int $revision = 0) => ['m' => json_encode(['final' => [array_merge($this->recording($minute, '4000.5'), ['revision' => $revision])]])];
        $redis = new class extends \Redis {
            public array $entries = [];

            public function xRead(array $streams, int $count = -1, int $block = -1): array|false|\Redis  // exclusive of the id, like XREAD
            {
                [$key, $after] = [array_key_first($streams), reset($streams)];
                $out = array_filter($this->entries, fn ($id) => strnatcmp($id, $after) > 0, ARRAY_FILTER_USE_KEY);

                return $out === [] ? [] : [$key => $out];
            }
        };
        $redis->entries = ['1-0' => $poll(1), '2-0' => $poll(2), '3-0' => $poll(2, 1)];  // minute 2 then a revision of it
        $ingest = app(CoinDcxBarIngest::class);

        $first = $ingest->fromBus($redis)['B-XAU_USDT'];
        $redis->entries['4-0'] = $poll(3);
        $second = $ingest->fromBus($redis)['B-XAU_USDT'];

        $this->assertSame([2, 1], [$first->counts->inserted, $second->counts->inserted]);  // the revision is never offered
        $this->assertSame(3, DB::table('instrument_bars')->where('instrument_id', $this->gold()->id)->count());
    }

    public function test_write_bars_takes_any_granularity_and_reports_conflicts_as_json(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'bars');
        $m15 = array_merge($this->recording(0, '4000.50'), ['granularity' => 'm15']);
        file_put_contents($file, json_encode($this->recording(1, '4000.55'))."\n".json_encode($m15)."\n");
        $this->artisan('marketdata:write-bars', ['file' => $file])->assertSuccessful();

        file_put_contents($file, json_encode($this->recording(1, '4000.99'))."\n");  // a different copy of a stored minute
        $this->artisan('marketdata:write-bars', ['file' => $file])
            ->expectsOutputToContain('"conflicts":[{"instrument_id":'.$this->gold()->id)
            ->assertSuccessful();

        $this->assertSame(['m1', 'm15'], DB::table('instrument_bars')->where('instrument_id', $this->gold()->id)
            ->orderBy('granularity')->pluck('granularity')->all());
        $this->assertSame('4000.550000', bcadd((string) DB::table('instrument_bars')->where('granularity', 'm1')->value('close'), '0', 6));
        unlink($file);
    }

    public function test_the_15_minute_archive_is_copied_as_m15(): void
    {
        DB::table('sentinel_raw_candles')->insert(['pair' => 'B-XAU_USDT', 'resolution' => '15', 'open_ms' => self::T,
            'open' => '4000.10', 'high' => '4001.20', 'low' => '3999.90', 'close' => '4000.70', 'volume' => '100.5']);
        $this->archive(0, '4000.50');

        $this->artisan('marketdata:import-coindcx-history', ['--resolution' => '15'])->assertSuccessful();

        $this->assertSame(['m15'], DB::table('instrument_bars')->where('instrument_id', $this->gold()->id)->pluck('granularity')->all());
    }
}
