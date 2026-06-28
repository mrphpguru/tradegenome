<?php

namespace Tests\Unit\Domain\Dataset;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\Services\CandleResampler;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class CandleResamplerTest extends TestCase
{
    private function bar(string $ts, float $o, float $h, float $l, float $c, ?float $v = null): Bar
    {
        return new Bar(CarbonImmutable::parse($ts), $o, $h, $l, $c, $v);
    }

    public function test_resamples_one_minute_bars_into_five_minute_bars(): void
    {
        $base = [
            $this->bar('2026-06-10 09:15', 100, 102, 99, 101, 10),
            $this->bar('2026-06-10 09:16', 101, 105, 100, 104, 12),
            $this->bar('2026-06-10 09:17', 104, 106, 103, 105, 8),
            $this->bar('2026-06-10 09:18', 105, 107, 104, 106, 9),
            $this->bar('2026-06-10 09:19', 106, 108, 105, 107, 11),
            $this->bar('2026-06-10 09:20', 107, 109, 106, 108, 5), // starts the next bucket
        ];

        $out = (new CandleResampler)->resample($base, 5);

        $this->assertCount(2, $out);
        // First 5-min bar aggregates 09:15–09:19.
        $this->assertSame('2026-06-10 09:15:00', $out[0]->ts->toDateTimeString());
        $this->assertSame(100.0, $out[0]->open);   // first open
        $this->assertSame(108.0, $out[0]->high);   // max high across the group
        $this->assertSame(99.0, $out[0]->low);     // min low across the group
        $this->assertSame(107.0, $out[0]->close);  // last close
        $this->assertSame(50.0, $out[0]->volume);  // 10+12+8+9+11
        // The lone 09:20 bar is its own (partial) bucket.
        $this->assertSame('2026-06-10 09:20:00', $out[1]->ts->toDateTimeString());
        $this->assertSame(108.0, $out[1]->close);
    }

    public function test_buckets_restart_each_trading_day(): void
    {
        $base = [
            $this->bar('2026-06-10 15:29', 100, 100, 100, 100),
            $this->bar('2026-06-11 09:15', 200, 200, 200, 200), // next day → new bucket, not merged
        ];

        $out = (new CandleResampler)->resample($base, 5);

        $this->assertCount(2, $out);
        $this->assertSame('2026-06-10', $out[0]->ts->toDateString());
        $this->assertSame('2026-06-11', $out[1]->ts->toDateString());
    }

    public function test_one_minute_target_returns_the_base_untouched(): void
    {
        $base = [$this->bar('2026-06-10 09:15', 100, 101, 99, 100)];

        $this->assertSame($base, (new CandleResampler)->resample($base, 1));
    }
}
