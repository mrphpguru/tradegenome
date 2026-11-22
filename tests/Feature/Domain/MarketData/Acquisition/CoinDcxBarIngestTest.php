<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\MarketData\Acquisition\Services\CoinDcxBarIngest;
use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** CoinDCX bars into the one store (docs/api-work/14 P3): the write-bars door and the live bus ingest. */
class CoinDcxBarIngestTest extends TestCase
{
    use RefreshDatabase;

    private const T = 1763769600000; // 2025-11-22 00:00 UTC

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('marketdata:onboard-coindcx')->assertSuccessful();
    }

    private function gold(): Instrument
    {
        return Instrument::query()->where('canonical_key', 'COINDCX:XAUUSDT:PERP')->firstOrFail();
    }

    private function recording(int $minute, string $close): array
    {
        return ['record' => 'bar', 'instrument_id' => $this->gold()->id, 'granularity' => 'm1',
            'open_time' => gmdate('Y-m-d\TH:i:s', intdiv(self::T, 1000) + $minute * 60).'.000+00:00',
            'open' => '4000.10', 'high' => '4001.20', 'low' => '3999.90', 'close' => $close, 'volume' => '12.345',
            'open_interest' => null, 'provider' => 'coindcx', 'received_at' => '2025-11-22T00:05:00.000+00:00', 'state' => 'final', 'revision' => 0];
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

}
