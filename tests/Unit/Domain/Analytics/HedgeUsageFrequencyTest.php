<?php

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\HedgeUsageFrequency;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

class HedgeUsageFrequencyTest extends TestCase
{
    public function test_key_is_hedge_usage_frequency(): void
    {
        $this->assertSame(MetricKey::HedgeUsageFrequency, (new HedgeUsageFrequency)->key());
    }

    public function test_empty_collection(): void
    {
        $value = (new HedgeUsageFrequency)->calculate(collect());
        $this->assertFalse($value->hasSamples());
        $this->assertSame('0', $value->value);
    }

    public function test_no_groups_means_zero_hedge_usage(): void
    {
        $value = (new HedgeUsageFrequency)->calculate($this->fixture([
            ['group' => null],
            ['group' => null],
            ['group' => null],
        ]));
        $this->assertSame('0.0000', $value->value);
        $this->assertSame(3, $value->sampleSize);
    }

    public function test_group_with_single_execution_is_not_counted_as_hedged(): void
    {
        // A group with only one execution in the result set isn't a hedge —
        // the sibling could be outside the period, but per the documented
        // semantic we only count groups with multiple members IN THE INPUT.
        $value = (new HedgeUsageFrequency)->calculate($this->fixture([
            ['group' => 10],
            ['group' => null],
            ['group' => null],
        ]));
        $this->assertSame('0.0000', $value->value);
    }

    public function test_executions_in_multi_execution_group_count_as_hedged(): void
    {
        // 2 executions in group 10 + 2 standalone → 2/4 = 0.50
        $value = (new HedgeUsageFrequency)->calculate($this->fixture([
            ['group' => 10],
            ['group' => 10],
            ['group' => null],
            ['group' => null],
        ]));
        $this->assertSame('0.5000', $value->value);
        $this->assertSame(4, $value->sampleSize);
    }

    public function test_multiple_groups_each_with_multiple_members(): void
    {
        // group 10: 2; group 20: 3; standalone: 1 → 5/6 hedged
        $value = (new HedgeUsageFrequency)->calculate($this->fixture([
            ['group' => 10], ['group' => 10],
            ['group' => 20], ['group' => 20], ['group' => 20],
            ['group' => null],
        ]));
        $this->assertSame('0.8333', $value->value);
    }

    private function fixture(array $specs): Collection
    {
        return collect($specs)->map(function (array $spec): StrategyExecution {
            $exec = new StrategyExecution([
                'user_id'             => 1,
                'strategy_version_id' => 1,
                'symbol'              => 'NIFTY',
                'market'              => 'nse',
                'direction'           => 'long',
                'status'              => 'closed',
                'planned_at'          => CarbonImmutable::parse('2026-05-10 09:00:00'),
                'opened_at'           => CarbonImmutable::parse('2026-05-10 09:15:00'),
                'closed_at'           => CarbonImmutable::parse('2026-05-10 15:00:00'),
            ]);
            // execution_group_id is not in $fillable on StrategyExecution? Let me check.
            // It IS in $fillable. Set it via attribute.
            $exec->execution_group_id = $spec['group'];

            return $exec;
        });
    }
}
