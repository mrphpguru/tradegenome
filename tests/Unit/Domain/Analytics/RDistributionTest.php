<?php

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\Metrics\RDistribution;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

class RDistributionTest extends TestCase
{
    public function test_empty_distribution_returns_nulls(): void
    {
        $result = (new RDistribution)->calculate(collect());

        $this->assertSame(0, $result['count']);
        $this->assertNull($result['min']);
        $this->assertNull($result['median']);
        $this->assertNull($result['mean']);
    }

    public function test_distribution_summary_for_known_set(): void
    {
        $result = (new RDistribution)->calculate($this->fixture([
            '-2.0', '-1.0', '0.5', '1.0', '3.0',
        ]));

        $this->assertSame(5, $result['count']);
        $this->assertSame(-2.0, $result['min']);
        $this->assertSame(3.0, $result['max']);
        $this->assertSame(0.5, $result['median']);
        $this->assertEqualsWithDelta(0.3, $result['mean'], 0.001);
    }

    public function test_executions_without_r_are_excluded(): void
    {
        $result = (new RDistribution)->calculate(collect([
            $this->exec('1.5'),
            $this->exec(null),
            $this->exec('2.0'),
        ]));

        $this->assertSame(2, $result['count']);
    }

    /**
     * @param  list<string>  $rs
     */
    private function fixture(array $rs): Collection
    {
        return collect($rs)->map(fn (string $r) => $this->exec($r));
    }

    private function exec(?string $r): StrategyExecution
    {
        return new StrategyExecution([
            'user_id'             => 1,
            'strategy_version_id' => 1,
            'symbol'              => 'NIFTY',
            'market'              => 'nse',
            'direction'           => 'long',
            'status'              => 'closed',
            'planned_at'          => CarbonImmutable::parse('2026-05-10 09:00:00'),
            'opened_at'           => CarbonImmutable::parse('2026-05-10 09:15:00'),
            'closed_at'           => CarbonImmutable::parse('2026-05-10 15:00:00'),
            'realized_r'          => $r,
        ]);
    }
}
