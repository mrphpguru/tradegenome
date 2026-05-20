<?php

namespace Tests\Unit\Domain\Seeds;

use App\Domain\Seeds\Clock\DeterministicClock;
use PHPUnit\Framework\TestCase;

class DeterministicClockTest extends TestCase
{
    public function test_default_anchor_is_fixed_in_kolkata_timezone(): void
    {
        $clock = DeterministicClock::default();

        $this->assertSame('2026-05-15 09:00:00', $clock->anchor->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Kolkata', $clock->anchor->timezoneName);
    }

    public function test_days_ago_is_relative_to_anchor(): void
    {
        $clock = DeterministicClock::default();

        $this->assertSame('2026-05-08 09:00:00', $clock->daysAgo(7)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-15 09:00:00', $clock->daysAgo(30)->format('Y-m-d H:i:s'));
    }

    public function test_day_offset_at_sets_time_of_day(): void
    {
        $clock = DeterministicClock::default();

        $moment = $clock->dayOffsetAt(-3, 11, 45);

        $this->assertSame('2026-05-12 11:45:00', $moment->format('Y-m-d H:i:s'));
    }

    public function test_session_open_and_close_use_indian_market_hours(): void
    {
        $clock = DeterministicClock::default();

        $open = $clock->sessionOpen(0);
        $close = $clock->sessionClose(0);

        $this->assertSame('2026-05-15 09:15:00', $open->format('Y-m-d H:i:s'));
        $this->assertSame('2026-05-15 15:30:00', $close->format('Y-m-d H:i:s'));
    }

    public function test_session_open_skips_weekends(): void
    {
        $clock = DeterministicClock::default();

        // 2026-05-15 is a Friday; offset +1 lands on Saturday → skip to Monday.
        $next = $clock->sessionOpen(1);

        $this->assertSame('Monday', $next->format('l'));
        $this->assertSame('09:15:00', $next->format('H:i:s'));
    }

    public function test_anchor_override_round_trips(): void
    {
        $clock = DeterministicClock::withAnchor('2026-01-02 09:00:00');

        $this->assertSame('2026-01-02 09:00:00', $clock->anchor->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Kolkata', $clock->anchor->timezoneName);
    }

    public function test_repeated_calls_with_same_inputs_are_deterministic(): void
    {
        $first  = DeterministicClock::default();
        $second = DeterministicClock::default();

        $this->assertSame(
            $first->sessionOpen(-5)->toIso8601String(),
            $second->sessionOpen(-5)->toIso8601String(),
        );
    }
}
