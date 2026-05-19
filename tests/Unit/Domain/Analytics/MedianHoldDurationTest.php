<?php

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\MedianHoldDuration;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

class MedianHoldDurationTest extends TestCase
{
    public function test_key(): void
    {
        $this->assertSame(MetricKey::MedianHoldMinutes, (new MedianHoldDuration)->key());
    }

    public function test_empty(): void
    {
        $v = (new MedianHoldDuration)->calculate(collect());
        $this->assertFalse($v->hasSamples());
        $this->assertSame('minutes', $v->unit);
    }

    public function test_median_of_odd_count(): void
    {
        // 20, 30, 60 → median = 30
        $v = (new MedianHoldDuration)->calculate($this->fixture([
            ['opened' => '2026-05-10 09:00:00', 'closed' => '2026-05-10 09:20:00'],
            ['opened' => '2026-05-10 10:00:00', 'closed' => '2026-05-10 10:30:00'],
            ['opened' => '2026-05-10 11:00:00', 'closed' => '2026-05-10 12:00:00'],
        ]));
        $this->assertSame('30.0', $v->value);
        $this->assertSame(3, $v->sampleSize);
    }

    public function test_median_of_even_count_interpolates(): void
    {
        // 10, 20, 30, 40 → median = 25
        $v = (new MedianHoldDuration)->calculate($this->fixture([
            ['opened' => '2026-05-10 09:00:00', 'closed' => '2026-05-10 09:10:00'],
            ['opened' => '2026-05-10 10:00:00', 'closed' => '2026-05-10 10:20:00'],
            ['opened' => '2026-05-10 11:00:00', 'closed' => '2026-05-10 11:30:00'],
            ['opened' => '2026-05-10 12:00:00', 'closed' => '2026-05-10 12:40:00'],
        ]));
        $this->assertSame('25.0', $v->value);
    }

    public function test_skips_executions_missing_opened_or_closed_timestamps(): void
    {
        $v = (new MedianHoldDuration)->calculate($this->fixture([
            ['opened' => '2026-05-10 09:00:00', 'closed' => '2026-05-10 09:30:00'],
            ['opened' => null,                  'closed' => '2026-05-10 10:00:00'],
            ['opened' => '2026-05-10 11:00:00', 'closed' => null],
        ]));
        $this->assertSame(1, $v->sampleSize);
        $this->assertSame('30.0', $v->value);
    }

    private function fixture(array $specs): Collection
    {
        return collect($specs)->map(function (array $spec): StrategyExecution {
            return new StrategyExecution([
                'user_id'             => 1,
                'strategy_version_id' => 1,
                'symbol'              => 'NIFTY',
                'market'              => 'nse',
                'direction'           => 'long',
                'status'              => 'closed',
                'planned_at'          => CarbonImmutable::parse('2026-05-10 09:00:00'),
                'opened_at'           => $spec['opened'] === null ? null : CarbonImmutable::parse($spec['opened']),
                'closed_at'           => $spec['closed'] === null ? null : CarbonImmutable::parse($spec['closed']),
            ]);
        });
    }
}
