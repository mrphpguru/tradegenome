<?php

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Metrics\LegKindFrequency;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

class LegKindFrequencyTest extends TestCase
{
    public function test_scale_in_frequency_averages_count_across_executions(): void
    {
        // Exec A: 2 scale-ins. Exec B: 1 scale-in. Exec C: 0.
        // Expected: 3 / 3 = 1.00
        $metric = new LegKindFrequency(LegKind::ScaleIn, MetricKey::ScaleInFrequency);

        $value = $metric->calculate(collect([
            $this->execWithLegs([LegKind::Entry, LegKind::ScaleIn, LegKind::ScaleIn, LegKind::Exit]),
            $this->execWithLegs([LegKind::Entry, LegKind::ScaleIn, LegKind::Exit]),
            $this->execWithLegs([LegKind::Entry, LegKind::Exit]),
        ]));

        $this->assertSame('1.00', $value->value);
        $this->assertSame(3, $value->sampleSize);
        $this->assertSame(MetricKey::ScaleInFrequency, $metric->key());
    }

    public function test_empty_collection(): void
    {
        $metric = new LegKindFrequency(LegKind::PartialExit, MetricKey::PartialExitFrequency);
        $value  = $metric->calculate(collect());
        $this->assertSame('0', $value->value);
        $this->assertFalse($value->hasSamples());
    }

    public function test_zero_frequency_for_uncommon_leg_kind(): void
    {
        $metric = new LegKindFrequency(LegKind::Stop, MetricKey::StopHitFrequency);
        $value  = $metric->calculate(collect([
            $this->execWithLegs([LegKind::Entry, LegKind::Exit]),
            $this->execWithLegs([LegKind::Entry, LegKind::Exit]),
        ]));
        $this->assertSame('0.00', $value->value);
        $this->assertSame(2, $value->sampleSize);
    }

    /**
     * @param  list<LegKind>  $kinds
     */
    private function execWithLegs(array $kinds): StrategyExecution
    {
        $execution = new StrategyExecution([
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

        $legs = collect($kinds)->map(function (LegKind $kind): TradeLeg {
            return new TradeLeg([
                'kind'        => $kind->value,
                'side'        => 'buy',
                'quantity'    => '10',
                'price'       => '100',
                'executed_at' => CarbonImmutable::parse('2026-05-10 09:15:00'),
            ]);
        });

        $execution->setRelation('legs', $legs);

        return $execution;
    }
}
