<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\LabBacktestService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

/**
 * Phase 2b: a stored sequential StrategyProcess is routed through SequenceEvaluator inside
 * LabBacktestService and produces a real backtest — so discretionary strategies get the same
 * summary / verdict / ledger pipeline as systematic ones.
 */
class SequentialBacktestRoutingTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;
    use SeedsCanonicalInstrument;

    public function test_a_stored_sequential_strategy_backtests_end_to_end(): void
    {
        $this->seedCanonicalInstrument('NIFTY');
        // Candles that walk the setup: extend → spike-high «rej» → red break below → short → target.
        $rows = [
            [100, 100, 100, 100],
            [101, 101, 101, 101],
            [104, 108, 104, 106],
            [106, 106, 100, 101],
            [100, 102, 78, 82],
        ];
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        foreach ($rows as [$o, $h, $l, $c]) {
            $this->canonicalBarFromLegacyRow([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm5', 'contract_expiry' => '',
                'ts' => $ts, 'open' => $o, 'high' => $h, 'low' => $l, 'close' => $c, 'volume' => 1000,
            ]);
            $ts = $ts->addMinutes(5);
        }

        $process = new StrategyProcess(
            direction: Direction::Bear,
            instrument: 'NIFTY',
            timeframe: 'm5',
            steps: [
                ProcessStep::waitFor(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]),
                ProcessStep::mark('rej', ['all' => [['left' => 'high', 'op' => 'gt', 'right' => 105]]]),
                ProcessStep::enterWhen(['all' => [
                    ['left' => 'close', 'op' => 'lt', 'right' => 'open'],
                    ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],
                ]]),
                ProcessStep::exit(risk: ['stop' => ['anchor' => 'previous', 'field' => 'high'], 'target' => ['r_multiple' => 3]]),
            ],
        );

        $strategy = StrategyDefinition::create([
            'name' => 'Rejection Short (NIFTY m5)', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm5',
            'created_by' => null, 'ruleset' => [], 'process_json' => $process->toArray(),
        ]);

        $result = app(LabBacktestService::class)->run(
            $strategy->fresh(),
            CarbonImmutable::parse('2026-05-14'), CarbonImmutable::parse('2026-05-15'),
            Granularity::M5, 100000, new CostModel,
        );

        $this->assertNotNull($result);
        $this->assertSame(1, $result->summary->tradeCount);
        $this->assertSame(80.0, $result->report->outcomes[0]->exitPrice); // routed through SequenceEvaluator
    }
}
