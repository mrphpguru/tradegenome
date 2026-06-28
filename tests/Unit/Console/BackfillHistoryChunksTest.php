<?php

namespace Tests\Unit\Console;

use App\Console\Commands\BackfillHistoryCommand;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class BackfillHistoryChunksTest extends TestCase
{
    public function test_chunks_splits_a_range_into_inclusive_non_overlapping_windows(): void
    {
        $windows = (new BackfillHistoryCommand)->chunks(
            CarbonImmutable::parse('2026-01-01'),
            CarbonImmutable::parse('2026-01-10'),
            4,
        );

        $this->assertCount(3, $windows);
        $this->assertSame(['2026-01-01', '2026-01-04'], [$windows[0][0]->toDateString(), $windows[0][1]->toDateString()]);
        $this->assertSame(['2026-01-05', '2026-01-08'], [$windows[1][0]->toDateString(), $windows[1][1]->toDateString()]);
        // Final window is clamped to `to`, not chunkDays past it.
        $this->assertSame(['2026-01-09', '2026-01-10'], [$windows[2][0]->toDateString(), $windows[2][1]->toDateString()]);
    }

    public function test_a_single_short_range_is_one_window(): void
    {
        $windows = (new BackfillHistoryCommand)->chunks(
            CarbonImmutable::parse('2026-06-01'),
            CarbonImmutable::parse('2026-06-10'),
            30,
        );

        $this->assertCount(1, $windows);
        $this->assertSame('2026-06-10', $windows[0][1]->toDateString());
    }
}
