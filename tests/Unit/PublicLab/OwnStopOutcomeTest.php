<?php

namespace Tests\Unit\PublicLab;

use App\Domain\PublicLab\Support\OwnStopOutcome;
use PHPUnit\Framework\TestCase;

class OwnStopOutcomeTest extends TestCase
{
    private const T0 = 1_765_000_000_000;

    /** long from 100, rule stop 98 (risk 2), target 104 */
    private function bars(array $lowsHighs): array
    {
        return array_map(fn ($lh, $i) => [self::T0 + $i * 60_000, '100', (string) $lh[1], (string) $lh[0], (string) (($lh[0] + $lh[1]) / 2)], $lowsHighs, array_keys($lowsHighs));
    }

    public function test_a_tighter_stop_is_hit_before_the_rules_winning_exit(): void
    {
        $bars = $this->bars([[99.5, 100.5], [98.8, 101], [100, 104]]);
        $this->assertSame(['r' => -0.5, 'how' => 'stop'], OwnStopOutcome::of($bars, 'long', 100, 98, 104, self::T0, self::T0 + 120_000, 2.0, 0.5));
        $this->assertSame(['r' => 2.0, 'how' => 'rule_exit'], OwnStopOutcome::of($bars, 'long', 100, 98, 104, self::T0, self::T0 + 120_000, 2.0, 1.0));
    }

    public function test_a_wider_stop_outlives_the_rules_stop_and_runs_to_the_target(): void
    {
        $bars = $this->bars([[99, 100.5], [97.9, 99], [97.5, 101], [100, 104.2]]);
        $this->assertSame(['r' => 2.0, 'how' => 'target'], OwnStopOutcome::of($bars, 'long', 100, 98, 104, self::T0, self::T0 + 60_000, -1.05, 1.5));
        $this->assertSame(['r' => -1.05, 'how' => 'rule_exit'], OwnStopOutcome::of($bars, 'long', 100, 98, 104, self::T0, self::T0 + 60_000, -1.05, 1.0));
    }

    public function test_a_short_with_a_wider_stop_hit_later_and_no_risk_means_no_answer(): void
    {
        $bars = $this->bars([[99.5, 101], [99, 102.1], [98, 104.5]]);
        $this->assertSame(['r' => -2.0, 'how' => 'stop'], OwnStopOutcome::of($bars, 'short', 100, 102, 96, self::T0, self::T0 + 60_000, -1.0, 2.0));
        $this->assertNull(OwnStopOutcome::of($bars, 'short', 100, 100, 96, self::T0, self::T0 + 60_000, -1.0, 1.0));
    }
}
