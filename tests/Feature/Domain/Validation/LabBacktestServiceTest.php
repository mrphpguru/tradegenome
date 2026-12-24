<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\LabBacktestService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class LabBacktestServiceTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;
    use SeedsCanonicalInstrument;

    /** @param float[] $closes */
    private function seedCloses(array $closes): void
    {
        $this->seedCanonicalInstrument('NIFTY');
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        foreach ($closes as $c) {
            $this->canonicalBarFromLegacyRow([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '',
                'ts' => $ts, 'open' => $c, 'high' => $c, 'low' => $c, 'close' => $c, 'volume' => 1000,
            ]);
            $ts = $ts->addMinute();
        }
    }

    private function emaStrategy(): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'EMA2', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => [
                'indicators' => ['ema2' => ['fn' => 'ema', 'input' => 'close', 'period' => 2]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema2']]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema2']]]],
            ],
        ]);
    }

    public function test_summary_metrics_are_consistent_with_engine_outputs(): void
    {
        $this->seedCloses([10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 15, 30, 31, 20, 19]); // ≥1 completed trade once ema2 is warm (library: idx9)
        $service = app(LabBacktestService::class);

        $result = $service->run(
            $this->emaStrategy(),
            CarbonImmutable::parse('2026-05-14'), CarbonImmutable::parse('2026-05-15'),
            Granularity::M1, 100000, new CostModel,
        );

        $this->assertNotNull($result);
        $this->assertGreaterThanOrEqual(1, $result->summary->tradeCount);

        // Win rate is derived from the engine's per-trade returnPct — verify the derivation.
        $returns = array_map(fn ($o) => $o->returnPct, $result->report->outcomes);
        $expectedWinRate = round(count(array_filter($returns, fn ($r) => $r > 0)) / count($returns) * 100, 1);

        $this->assertSame($result->report->tradeCount, $result->summary->tradeCount);
        $this->assertSame($expectedWinRate, $result->summary->winRatePct);
        $this->assertSame($result->report->avgReturnPct, $result->summary->expectancyPct);
        $this->assertSame($result->simulation->netReturnPct, $result->summary->netReturnPct);
    }

    public function test_returns_null_without_candles(): void
    {
        $result = app(LabBacktestService::class)->run(
            $this->emaStrategy(),
            CarbonImmutable::parse('2026-05-14'), CarbonImmutable::parse('2026-05-15'),
            Granularity::M1, 100000, new CostModel,
        );

        $this->assertNull($result);
    }
}
